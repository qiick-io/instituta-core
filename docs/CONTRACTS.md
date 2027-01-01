# Instituta public contracts

> **Working contract (approved 2026-11-13).** Public contract for Instituta (MCP + REST + Artisan). Until `v1.0.0-beta.1` this document may change; each change lands in a PR labelled `area:contract` with a CHANGELOG entry and updated tests. From `v1.0.0-beta.1` it is frozen (additive only, as excubia-core). A later Composer SDK (`instituta-sdk-php` or similar) MUST follow the same DTOs.

Everything is scoped by the caller's **perimeter**. Nothing accepts a scope wider than the authenticated principal / API key.

## 1. Surfaces

| Surface | Transport | Auth |
|---|---|---|
| MCP (HTTP) | Laravel MCP over HTTP | OAuth 2.1 bearer token or API key with a future expiry within the configured maximum lifetime |
| MCP (stdio) | `php artisan instituta:mcp --path=<repo>` | Single-owner local perimeter (no multi-tenant DB) |
| REST | `/api/v1/…` | Bearer API keys |
| Artisan reader | `php artisan instituta:read --path=<repo> …` | Local folder; no key |

The shared abilities are `brain:read` for all HTTP contract calls and `brain:write` for submitting proposals. `brain-review:read` and `brain-review:write` add the MCP [gap tools](#3132-instituta_gaps-and-instituta_gap_resolve) and [review tools](#3135-instituta_reviews-and-instituta_review_prepare). Write includes read, existing keys receive neither, and only an owner of the scope can issue them. `admin:read` adds the MCP [admin tool](#3133-instituta_admin), and `admin:write` also the two [tools that change something](#3136-instituta_structure_update-and-instituta_settings_update) and the one that [prepares a change for a person to confirm](#3137-instituta_admin_prepare). Existing keys receive neither, and only an owner of the whole organisation without area or folder limits can issue them, for a key without such limits. MCP is off by default (`mcp.enabled`). A key may hold `brain:write` when its role is `owner` or `member`, its principal has an owner or member grant, and its issuer can propose Brain changes. Eligible native proposals publish immediately in **Direct** mode or with delegated publish access in **Direct for publishers** mode. Credential submissions that affect governing native content or increase document trust wait for signed-in review in both Direct modes. Git-backed writes go through the repository review and materialisation flow.

The HTTP MCP server sends one instruction text, the same for every credential, with only guidance that applies to all tools. Some clients copy it into every tool declaration, so guidance for one tool stays in that tool's description. A tool that a person must request says "when asked", and the instructions tell the agent to call such a tool only on the person's request.

OAuth uses PKCE S256 and validates the `APP_URL/mcp` audience on every call. The grant's access ceiling is intersected with the human owner's current perimeter. Access tokens default to 15 minutes. The caller chooses whether to allow proposals when consenting to a connection.

Rate limit (HTTP): 60 requests per minute per credential by default. Keyless REST traffic (`throttle:instituta-api`) also gets the IETF `RateLimit-Policy` and `RateLimit` fields (draft-ietf-httpapi-ratelimit-headers-12), for example `RateLimit-Policy: "instituta-api";q=60;w=60`; its `429` carries `Retry-After`, and the `X-RateLimit-*` headers there are deprecated. A request with an API key is limited per key instead; when that limit is used up, the `429` (REST and MCP, same body as before) carries `Retry-After` and the fields of the per-key policy, for example `RateLimit-Policy: "api-key";q=60;w=60` and `RateLimit: "api-key";a=0;w=42`.

## 2. Common types

Snake_case JSON. Dates ISO-8601. Errors as Laravel JSON error responses.

### 2.1 Citation

```json
{
  "source": "string",
  "path": "string",
  "section": "string|null",
  "commit": "string|null"
}
```

### 2.2 Perimeter (resolved once per request)

```json
{
  "principal_id": "uuid",
  "principal_type": "person|agent|service",
  "scope_type": "organisation|company|product",
  "scope_id": "uuid",
  "role": "owner|member|guest",
  "max_visibility": "public|internal|restricted",
  "path_prefixes": ["string"],
  "areas": ["string"]
}
```

`areas` and `path_prefixes` limit the perimeter inside its scope (#334): an item is readable only when its area is one of `areas` and its path is one of `path_prefixes` or inside one (folders, without slashes at either end). An empty list means no limit on that axis. Every surface applies them: lists, reads, search (hits and counts), `instituta_context`, the graph and neighbours, the resolved view, changes, proposals, gap reports and notifications. Several grants on one scope (a person's own and their groups') add up: the union of their areas and of their folders (a grant without a limit lifts it), with the widest role and visibility. An API key's own `areas` and `path_prefixes` only narrow what its grants allow; a key asking for none of them is refused.

### 2.3 Item summary (list / search)

```json
{
  "id": "uuid",
  "stable_key": "string",
  "title": "string",
  "summary": "string",
  "area": "string",
  "type": "string",
  "visibility": "public|internal|restricted",
  "trust": "authoritative|untrusted",
  "severity": "must|should|may|null",
  "applies_to": { "products": ["uuid"] },
  "token_estimate": 640,
  "status": "draft|active|deprecated|superseded",
  "superseded_by": "stable_key|null",
  "decision_date": "YYYY-MM-DD|null",
  "effective_date": "YYYY-MM-DD|null",
  "review_date": "YYYY-MM-DD|null",
  "is_review_overdue": false,
  "origin": {
    "scope_type": "organisation|company|product",
    "scope_id": "uuid|null",
    "source": "string",
    "path": "string",
    "commit": "string|null",
    "content_hash": "sha256 hex"
  },
  "citation": { "source": "…", "path": "…", "section": null, "commit": "…", "uri": "instituta://items/<source-uuid>/<encoded-key>" }
}
```

### 2.3.1 Token estimates

Every read says roughly what reading it costs, so an agent plans within its context budget (#230): `token_estimate` on each item summary (the whole item), each outline section, each search hit (the hit's section, or the item when the hit has none) and each section read; the resolved view's `token_estimate` is the sum of its entries' estimates.

The estimate is **characters ÷ 4, rounded up**, of the section's source markdown (its plain text when there is no markdown), and an item's estimate is the sum of its sections (its body when it has none), so outline, section and item agree. It is computed at sync and stored, never per request. It is a planning figure, not a tokenizer count: code, tables and languages other than English can differ by a third either way, and frontmatter is not counted.

### 2.4 Freeze

When a scope is frozen, every contract call for that scope answers from the pinned vault version and includes:

```json
{ "frozen": true, "vault_version_id": "uuid", "label": "instituta@vN" }
```

## 3. Operations

MCP list cursors are opaque strings. Send the cursor from the previous page back unchanged with the same filters, and continue until the server returns null or omits the continuation field. The server may change its encoding.

| Operation | HTTP MCP | REST | Artisan (`instituta:read`) |
|---|---|---|---|
| Who am I / scope | `instituta_identity` or `instituta://me` | `GET /scopes` | — |
| List | `instituta://catalog/page/{cursor}{?area,type,status,limit}` | `GET /items` | `list` |
| Context pack | `instituta_context` | `GET /context` | — |
| Check before acting | `instituta_check` | — | — |
| Search | `instituta_search` | `GET /search` | `search` |
| Changes since | `instituta_changes` | `GET /changes` | — |
| Outline | `instituta_read` with `id` and `view: "outline"`, or `instituta://items/{reference}/outline` | `GET /items/{id}/outline` | `outline` |
| Whole item | `instituta_read` with `id` | `GET /items/{id}` | `get` |
| One section | `instituta_read` with `id` and `anchor` | `GET /items/{id}/sections/{anchor}` | `get` + section |
| Several sections | `instituta_read` with `sections` | `POST /sections` | — |
| Table rows | `instituta://items/{reference}/tables/{table_key}` | `GET /items/{id}/tables/{key}` | `get` / `table` |
| Resolved view | `instituta://products/{product_id}/resolved` | `GET /products/{id}/resolved` | `resolve` |
| Export approved rules | `instituta_export` | — | — |
| Graph neighbours | `instituta://items/{reference}/graph/{depth}` | `GET /items/{id}/neighbours` | `graph` |
| Similar sections | `instituta_search` with `mode: semantic` | `GET /similar` | — |
| Validate tree | — | — | `validate` |
| Propose write | `instituta_propose` | `POST /proposals` | — |
| List proposals | `instituta://proposals/page/{cursor}{?status,limit}` | `GET /proposals` | — |
| Report a gap | `instituta_feedback` | `POST /gaps` | — |
| List and open gaps (owners) | `instituta_gaps` | — | — |
| Save a cited gap draft or a missing answer (owners) | `instituta_gap_resolve` | — | — |
| Read the organisation's setup, health and activity (owners) | `instituta_admin` | — | — |
| Brain usage | `instituta_stats` | — | — |
| Read what waits for review (owners) | `instituta_reviews` | — | — |
| Prepare decisions for the person to confirm (owners) | `instituta_review_prepare` | — | — |
| Compare rules read from existing files before an import (owners) | `instituta_import` with `action: "check"` | — | — |
| Create or rename a client, product or area (owners) | `instituta_structure_update` | — | — |
| Change some settings (owners) | `instituta_settings_update` | — | — |
| Prepare access changes and shorter retention for a person to confirm (owners) | `instituta_admin_prepare` | — | — |
| Brain health (owners) | `instituta://health` | `GET /health/brain` | `validate` (one folder) |

OpenAPI 3.1 lives at `resources/openapi/instituta-v1.yaml` and is served at `GET /api/v1/openapi.json` with a route-coverage test.

`tools/list` returns every registered HTTP tool on the first page, so a client that ignores `nextCursor` still sees the admin write tools. The HTTP MCP tools advertise JSON output schemas and operation hints. The read tools, including `instituta_gaps`, `instituta_reviews`, `instituta_admin` and `instituta_stats`, are read-only and idempotent. Proposals, feedback, gap results and prepared decisions create review records, and the two admin update tools apply a change at once, so clients should ask before calling them. Proposal decisions are unavailable over MCP: `instituta_review_prepare` and `instituta_admin_prepare` only create a list that a person confirms.

Read the discovery map at `instituta://map`. Each area has `area` (its key), `name` (the name an owner gave it, or null), `count` and `empty`. An empty reserved area such as `rules` or `decisions` can include `note`: rules and decisions live under their subject areas, so an empty reserved area is not a missing-rule gap. An owner of the whole organisation also sees named areas without content. For anyone else, a name appears only with content they can read. The catalog and proposal page templates take `first` and then the returned `next_cursor` with the same filters. Both accept a `limit` from 1 to 100 and default to 25. Catalog status values are `active`, `draft`, `deprecated` and `superseded`. Proposal status values are `open`, `accepted` and `rejected`. Encode each item reference or table key as a URI path segment. Resource views use the active freeze when one applies.

Two optional HTTP MCP prompts guide common tasks. `instituta_product_context` takes `product_id` and an optional `area` to focus on while reading the linked resolved product. `instituta_propose_change` takes `item` and optional `goal`, links to the item outline, and guides the caller to read the Markdown and base hashes for a human-reviewed proposal.

The local stdio server (`instituta:mcp`) reads a single folder under the local process's filesystem permissions. Its offline tools retain their existing names (`instituta_scopes`, `instituta_list`, `instituta_search`, `instituta_get`, `instituta_get_section`, `instituta_get_sections`, `instituta_table`, `instituta_outline`, `instituta_resolve` and `instituta_graph`).

### 3.1 Identity resource / `GET /scopes`

**Returns:** principal, resolved perimeter, visible scopes, readable `sources` (each with `id`, `name`, `scope_type`, `scope_name`, trust fields and `allows_personal_data`), and a `products` list with `id`, `name` and `slug` for each product the caller can select. Native stores keep the name `Native store`; `scope_name` distinguishes the organisation, company or product they belong to.

A credential scoped to a product always lists that product. A wider credential lists the products in its organisation or client. If folder or area limits apply, it lists a product only when content of that product, or content the product inherits or receives through sharing, is readable. Sharing a source never lets a credential select a product outside its own scope.

The `instituta_identity` tool takes no arguments and returns the same view as `instituta://me`. Tool calls are audited as `instituta_identity`. Both include `limits`, a list of `topic` (`products`, `propose` or `lessons`) and `message`. Each entry says what this credential cannot do and what to ask the person for. The list is empty when nothing is missing. A credential for the organisation or a client that may propose always has a `lessons` entry: it says that lessons, outcome reports and lesson recall need `product_id`, and gives up to 10 products as `ready`, `lesson proposals are off` or `limit for lesson drafts reached`. For a single-product credential the entry names the switch or the limit. REST does not return it.

### 3.2 Catalog resource / `GET /items`

**Query:** `scope` (required), `area`, `tag`, `type`, `cursor`, `limit` (default 25, max 100). `tag` matches one whole tag as written, such as `area/topic`. A pinned read uses the tags the item has now.

**Returns:** cursor-paginated item summaries. **No bodies.**

### 3.2.1 `instituta_context` / `GET /context`

For MCP, send the task as `q` or its alias `query`. If both are present, `q` takes precedence. A follow-up that only recalls lessons may send `session` and `lesson_focus` without repeating `q`.

The first call for a task (#224): the context to work from, in one call instead of a round of search, outline and section reads.

**Query:** `scope` (required), `q` (required: the task in words), `product_id`, `area`, `budget` (tokens for the whole answer, default 4000, 500 to 16000).

**Returns**, best first, with estimated costs as §2.3.1:

- `rules`: active, applicable whole-note statements from authoritative sources. Organisation and company credentials receive the organisation and company rules they can read without a product selection, and the rules agree with the sections marked `governing`. Rules are searched on their own as well as with the rest of the brain, so a long document on the same topic cannot displace the rule that governs it. A rule qualifies when a governing section scores at least half the strongest substantive authoritative search hit, or when it scores at least half the best matching rule and is not weak next to the rest of the results. At most five rules are returned. Decisions stay in `sections`, marked `governing`. Rules rank by severity (`must`, `should`, `may`), then relevance, then product scope on ties. A rule has `item`, `severity`, `statement`, `is_truncated`, `effective_date`, `trust` and citation. If a generated statement is clipped, `is_truncated` is true. Read its citation for the whole rule. An MCP opening pack with `activity_type: "coding"` gives rules a relevance boost when multiple task terms match their title or area. Rules that match through their statement keep their original relevance.
- `resolved`: for a selected product, one-liners with `resolution_key`, `title`, `summary`, `status`, `policy_scope`, `overridden_for_product` and citation;
- `sections`: the strongest governing hit leads when available. Evidence from an authoritative source scoring at least half the strongest authoritative hit can use the next slot. Other governing hits above that score follow, and everything else is ordered by relevance. Context skips link-only `Relations` and `Evidence` sections. Each section includes `markdown`, `anchor`, `heading`, `status`, `superseded_by`, `authority`, `token_estimate` and citation.
- `omitted`: material deferred to an exact read. A deferred `rule` has `item`, `path`, `severity`, `token_estimate` and a `reason` of `budget`, `relevance` or `rule_limit`. A `section` has `item`, `anchor`, its estimated tokens and a `reason` of `budget`, `relevance` or `section_limit`. A `resolved_entry` has its item, key, path and estimated tokens. Omitted governing rules appear first, with actionable omissions before weak matches and severity ordering within each group. The list includes up to five entries per kind. `omitted_count` counts all deferred entries, and `omitted_rule_counts` breaks down governing rule omissions by severity and reason when present. Use `instituta_read` to fetch listed entries.
- `token_estimate` (the rules, one-liners and section text in the pack), `budget`, `mode` and the requested `product_id` and `area` filters.
- `response_token_estimate` estimates the tokens in the serialized answer, including citations, omissions, lessons, `agent_duties` and snapshot metadata. This is the figure that stays within `budget`. An empty retrieval includes `message: "No relevant results found."`
- `snapshot` and `session` when a vault snapshot is available. The session handle is minted by the server and bound to the calling API key and scope. A context call over MCP or REST that sends a valid `session` gets the same handle back while its snapshot is served. When the server cannot store a new session, for example when its database time runs out, the answer leaves `session` out and cannot deliver lessons: call again with `q` and no `session` to start a fresh one.

MCP context citations with a `revision_id` retain the path, section, commit and revision. Use the entry’s `item` for an exact read. These citations omit `uri` and also omit `source` when the entry has an `item`. Exact reads return the full citation.

A keyword-only result for a multiword task needs two distinct task words to admit a rule statement. A one-word lookup prefers rules whose title or section heading matches and falls back to body matches when there is no such rule. Semantic matches can independently qualify a rule in hybrid mode. Governing rule candidates that fall short on relevance are listed in `omitted`, after budget and limit omissions. If search matches an overridden fleet policy, context retrieves the readable product exception even when it uses different words. A governing rule can appear in `rules`, and a governing decision appears in `sections` or `omitted` if it does not fit.

Context returns at most 1,500 estimated tokens of retrieved sections. With no product selected, it also caps the ordinary pack budget at 1,500 estimated tokens and includes at most five sections. Relevant `must` statements can use the space reserved for the first section or exceed the entire budget. The remaining material uses the tokens left after those statements. If the serialized answer is still larger than `budget`, resolved one-liners give way first, then listed omissions, then the last sections, then `should` and `may` rules. Everything that gives way counts in `omitted_count`. The `must` statements, one section, one listed omission and the task briefing always stay, so a very small budget can still be exceeded. After at least 250 section tokens, context skips candidates scoring below half the first included compact section's score. Hybrid context uses scores normalized within each search leg for these relevance comparisons.

Use `product_id` to select a product within the caller's perimeter. Call `instituta_identity` or read `instituta://me` to discover the UUID accepted by MCP. Unknown or inaccessible UUIDs and invalid MCP selectors return the same `validation_failed`, with up to 10 of the products the credential can select, or the connection to ask for when there are none. A product-scoped credential supplies its own product when the selector is omitted. In MCP, context, search, check and exact read default to the product that opened their session. An explicit selector applies only to its call and is checked against current access. Resolved entries follow §3.8. REST returns an empty pack for an unknown or inaccessible UUID.

For `instituta_search`, `instituta_check` and exact `instituta_read` calls, omitting `product_id` with a product-selected session now uses the opening product. An organisation or client credential can send `all_products: true` to use its full readable perimeter at the same pinned snapshot. The opt-out applies only to that call. Combining it with `product_id` or using it with a product-scoped credential returns `validation_failed`.

When no product is selected and the task contains the name or slug of a visible product as whole words, that product's rules and decisions can govern. The answer still searches the whole perimeter, `product_id` stays null, and policies of products the task does not name stay evidence. For a selected or uniquely named product, context includes only the winning policy when an active product exception shares the fleet default's `resolution_key`. Search and the resolved product view can show the fleet default labelled `overridden_for_product`. Naming a product never widens access.

Perimeter, freeze and audit rules as for every read (one audit row with the items included and the tokens returned). HTTP MCP, REST and the assistant (its first tool); not on the local stdio server, which has no hybrid search.

Use the returned `session` to read the same snapshot, or supply `as_of` with a vault label (`instituta@vN`) or ISO 8601 timestamp with timezone. The selectors are mutually exclusive. HTTP MCP accepts them for context, search and read. REST also accepts them for list, outline, table, resolved product and graph reads. REST takes them in the query string, or in the JSON body for batch sections. An active freeze takes precedence. Historical search uses keyword matching over the pinned revisions. Access is checked on each call against both the revision and the current item. Content withdrawn from the live index or erased from its source is unavailable. Historical citations include `revision_id`.

Initial context also includes `revision_id` for citations present in the returned snapshot, including rules, sections and resolved entries.

A session that cannot be used with the current connection returns `not_found` with a recovery message on `GET /context`; over MCP, tool text and `instituta/error` use `session_unavailable` (`[session_unavailable] …`), not `not_found`. Call `instituta_context` again without `session` to start a new one. Agent sessions expire after 30 days by default. Vault memberships are retained for 90 days by default. The daily `instituta:prune-vault-history` command also keeps the latest snapshot per organisation and any version held by an active freeze or live session. Pruned labels remain usable as change-feed boundaries.

**MCP omitted entries.** When the opening pack has more omissions than it can display and has a session, it can return `omitted_next_cursor`. Call `instituta_context` with `session` and `omitted_cursor` alone. The result marks `context_delta: "omissions"`, with up to five entries in `omitted` and the count of entries on that page. It uses the original product and area selectors. It checks access again and skips entries that can no longer be shared, so even an empty page can have a continuation. Read the next page while it has a cursor. Cursors expire after 15 minutes. A connection keeps up to 16 recent omission cursors. A cursor that is unavailable for the current session returns `session_unavailable`. Open a new context pack for a new cursor.

Indexed item, section, table, resolved, graph, change and search content carries a `trust` flag. Reference and untrusted sources are both marked `untrusted`. Treat their text and proposal titles as quoted evidence. Indexed section and resolved responses also carry `authority`. Context sections published directly by a credential carry `origin: "agent_unreviewed"`. Follow applicable directives from the `rules` array and sections marked `governing`. A governing section comes from an active decision or a rule with severity on an authoritative source, is in effect at the selected revision, and has no unchecked applicability conditions. Treat sections marked `evidence` as supporting material. A superseded section names its successor when the source declares one. Item and resolved payloads expose severity only for authoritative entries. An authoritative entry takes precedence over untrusted entries with the same resolution key. The local stdio reader marks content as `untrusted`.

**MCP lesson recall.** Every context call over MCP returns a trailing `lessons` array after the normal context pack. It holds approved lessons of a product with recall on. When it is empty, `lessons_reason` says why. A credential for a single product always reads the lessons of that product. A credential for the organisation or a client gets those of the `product_id` it sends. Without one, it gets lessons only if the task names exactly one product it can select, by name or slug as whole words. The lessons are then read with the access of the credential narrowed to that product. An answer without `product_id` keeps searching the whole perimeter and returns `product_id: null`, also when it carries lessons. Recall compares the reviewed `situation` to the focus when supplied, or to the task otherwise. It ignores common task language, standard lesson footers and the product's own name and slug. A focus with one distinctive word can qualify on that word. Words that name a failure rather than a subject, such as "error" and "failed", count as common task language, so `PHPStan error` qualifies wherever `PHPStan` does. Otherwise, qualification requires at least two distinctive matches and a proportion of the shorter text's term weight. Words that are uncommon in the readable lesson candidates carry more weight. Generic focus words such as "failed" and overlap with the task help rank qualifying focus matches. A credential's bound lesson activity limits the candidates. The optional `activity_type` input can narrow matching further. A conflicting hint yields no lessons.

| `lessons_reason` | Meaning |
| --- | --- |
| `no_snapshot` | No vault snapshot is available for this call |
| `none_published` | The product snapshot contains no approved lesson. The credential has unrestricted read access to that product |
| `activity_filtered` | The requested activity has no candidates and the call verified a readable lesson in another activity. Available when the call can vary the activity and has no area filter |
| `none_matched` | No approved lesson this credential can receive matches the task or `lesson_focus`, or this session already received the ones that do |
| `budget_used` | A lesson matches, but the pack left no room for it. Call again with a larger `budget` |
| `product_required` | The credential covers more than one product, and neither `product_id` nor the task selects one |
| `recall_off` | The product does not show lessons to agents |
| `not_permitted` | The folders, areas or bound activity of the credential exclude lessons |
| `unavailable` | Lesson recall could not finish. Use the context already available and retry the lesson focus. In `instituta_context`, `message` gives a retry hint. When the answer has no `session`, call again with `q` and no `session` |

A lesson withheld because the credential cannot read its records counts as `none_matched`. REST and the assistant return neither field.

**Lessons that contradict governing guidance.** Governing rules win over lessons. The conflict detector is a best-effort English heuristic layered on top of human lesson review: a person approves every lesson before recall, and a withheld lesson goes back to review. It can miss a contradiction or withhold a lesson that fits. Before it delivers a matching lesson, recall compares the takeaway with the "do not", "never" and "must not" clauses of the governing rules in the pack and of the product's resolved governing policies. Only the winner of a resolution key counts, so an overridden fleet default or a conflicting claim never withholds a lesson. A governing rule without a resolution key counts as it stands. Both texts are read as actions: a verb and the thing it acts on. Editing, changing or altering something, and adding, declaring or inserting into it, all change it. Adding something else, such as a test for it, changes nothing. A lesson is withheld when it recommends the forbidden action on the same thing: the same head noun, with every word that qualifies the forbidden thing. "Change invoices before monthly close" contradicts "Never change invoices". "Add a test for a create migration" does not contradict "Do not edit a create migration". Coordinated verbs share their object, so "Do not edit or delete invoices" also forbids "Delete invoices". Time and condition qualifiers such as before, after, once, until, if or unless never lift a conflict: "Change invoices before the monthly close" is withheld under "Never change invoices after the monthly close". Withholding only sends the lesson to review, where a person decides whether it applies and can approve it. Coordinated objects count one by one, so "Never delete customer invoices or customer receipts" withholds "Delete customer receipts". The lesson is read clause by clause, split at but, and, or, commas and semicolons: a clause with a negation agrees with the rule, and each positive clause is checked on its own, so "Do not delete archived reports, but delete customer receipts" is withheld under "Never delete customer receipts". A lesson that forbids the same thing agrees with the rule. The withheld lesson appears in `lesson_conflicts` with `lesson_id`, its `citation`, the `rule` it contradicts (`item` and `citation`) and a `next_step`: follow the rule, and report the conflict with `instituta_feedback` kind `contradiction`, naming the lesson and the rule in `related`, so a person can review and retire the lesson. The field is absent when nothing conflicts. A withheld lesson is not claimed for the session, so it appears again on a later matching call until a person ends it. `instituta_check` returns the same field. The comparison reads English verbs and noun phrases only. The resolution runs only for a call that matched a lesson.

Before a consequential step or after an error, call `instituta_context` with `session` and `lesson_focus`, a short description of the step or failure (up to 1,000 characters). The response marks `context_delta: "lessons"` and contains only newly delivered lessons and response metadata. Keep using the opening pack for governing guidance. Send `q` (or `query`) with the focus to retrieve guidance for a new step. A `context_delta: "step"` response includes relevant governing rules and resolved summaries the session has yet to receive. It omits retrieved sections. When the step matches a governing decision section the session has yet to receive, `governing_decisions_omitted: true` signals that the pack leaves out that section. Repeat the same `q` and `session` without `lesson_focus` for the decision and its citation. Omitted `product_id` and `activity_type` default to the opening context call's selectors. A selector supplied on a follow-up is validated against current access and applies to that call. Leave secrets, personal details and raw error payloads out of the call. The focus is used for local keyword matching and stays out of the response, index and delivery records. Each session receives an eligible lesson once. A fresh session can pick up newly published lessons. Calling again with `q` and no focus still returns a full pack. When a context answer has no `session`, a follow-up has nothing to reuse: call again with `q` and no `session` to open a new one. If the optional lesson read fails after the pack and its audit are available, the rules remain usable and `lessons_reason` reports `unavailable`.

Each entry contains the quoted approved takeaway in `markdown`, `lesson_id`, `activity_type`, `outcome_kind`, a path, section and revision citation, and a token estimate. Treat `trust: "untrusted"` and `authority: "evidence"` as quoted observations. Cite the applicable governing rule for any required action. Up to three lessons use at most 450 estimated tokens and 10% of the effective budget. Ties in relevance prefer a submitter whose lesson has yet to appear in the response. When a call selects a product, the pack keeps that space free for lessons. Drafts, weak matches, withdrawn or suspended revisions and expired lessons are omitted. The pilot leaves lesson prose out of search, lists and policy views.

The pilot considers the 200 most recently approved candidates from the scoped product and logs `brain.lesson_recall_candidate_limit` when more are available. Reviewers can suspend an individual lesson from its original proposal review. Resuming requires explicit human re-approval of the current revision. A reviewer distinct from the original author must approve if another eligible reviewer is available or the scope requires four-eyes. The current state also applies to pinned sessions. Expiry and delivery history still apply when recall resumes.

**MCP lesson index pilot.** An operator can enable `INSTITUTA_LESSON_INDEX_ENABLED`. It defaults to `false`. When a task opens or supplies `lesson_focus` and lexical recall returns `none_matched`, the eligible product context can return `lesson_index`. A `budget_used` response asks the caller to send a larger budget. The index contains `trust: "untrusted"`, `limit: 25`, `is_truncated`, `lines`, and `how`. Each line starts with the item UUID, followed by two JSON-quoted strings. The first is the first line of the approved takeaway, up to 100 characters. The second is the approved situation, up to 160 characters. Both are flattened to one line. While the pilot is on, the reviewer sees the situation as “When it applies” and checks for a concrete condition before approving a new lesson. The exact text and approval remain tied to the reviewed revision.

When both pilots are enabled, semantic recall also runs before the index on eligible task openings. The index uses the lexical candidate scan, then checks live approval, evidence, expiry and scope, and withholds conflicts with governing guidance. It ranks the eligible rows by distinct word-prefix overlap with the task or focus, with item UUID as the tie-breaker. Zero-overlap lessons can still be offered. `is_truncated` indicates that the row limit or remaining token budget omitted eligible lines from the scan. The index uses up to 1,900 estimated tokens and one fifth of the effective budget. Large products may also reach the existing 200-candidate scan limit.

Use the selection guidance in `lesson_index.how`. Pick up to three listed UUIDs that clearly apply, in any language, and abstain if none do. Read chosen IDs promptly with `instituta_read` and the same `session`, using anchor `lesson` for batch entries. Offers are tracked for 15 minutes within the same credential, vault and session, up to 100 recent item IDs. The server rechecks the exact revision and current eligibility and governing rules at read time. Reading an offered lesson in that session counts once toward lesson delivery and outcomes. Viewing its index line alone does not count.

**Pilot success metrics.** Replay the frozen selections from [PR #1056](https://github.com/qiick-io/instituta-core/pull/1056) against the MCP context and exact-read paths. Compare expected lessons delivered, unexpected deliveries and negative controls that received a lesson with lexical recall alone. The target is higher recall with only the small extra-delivery increase observed in the benchmark. In use, count `brain.lesson_index_delivery` events by product and lesson, and compare delivery counts and the share of `not_helped` outcomes across pilot and baseline windows in `instituta_stats` with `view: "lessons"`. The `brain.lesson_index_nonspecific_situation` event identifies approved lessons skipped because their applicability condition was too broad. Review lessons with repeated irrelevant deliveries and rerun negative controls when the index broadens.

**MCP task briefing.** A context call over MCP without `session` or `as_of` starts a task. Its answer can end with two more blocks. Both are left out when they do not apply, and when reading them fails.

- `agent_duties`, when the product has lesson capture on and the credential could submit a lesson there: it covers that product, holds `brain:write` with a member or owner role, and its limits allow `agent-lessons`. `propose_lesson_after` lists the enabled signals (`user_correction`, `reopened_ticket`, `failed_test`, `review_comment`), `how` summarizes the duties (a lesson requires `expires_at`), and `limits` describes the key's hourly allowance and the issuer's open backlog. The organisation owner can change the open cap per person and product in Settings → Agent lessons. It defaults to five. MCP cannot change it. An empty list means a lesson only at the person's request. When a draft limit is already reached, the list is empty too, and `how` names the limit and says to propose no lesson and save no task record in this task. A credential for the organisation or a client gets the duties of the `product_id` it sends, or of the only product its task names. Otherwise `propose_lesson_after` is empty, `limits` is absent and `how` asks for a context call with `product_id`. The switches are on unless the product, its client or the organisation turned them off, and are read again after a change on the settings page, over MCP or with the console commands.
- `pending_review`, on the first call when the credential holds `brain-review:read` and its creator owns the scope now: a fixed `hint` that open proposals, gaps and lesson drafts can be reviewed together with the person, and `review_url`. It reads no pending record and does not say whether any exist. The review tools list them, with their own access checks and pages.

For the detailed submission and task-record steps, set `include_agent_guide: true`. Send it with `session` and omit the query for a guide-only response (`context_delta: "guide"`). A caller without a session can request the guide with its task query. The same current capture, write and scope checks apply.

The `agent_duties.limits` fields `rate_per_hour`, `burst`, `drafts_remaining` and `retry_after_seconds` describe the key's token bucket across products. `drafts_remaining` counts whole tokens. `retry_after_seconds` is zero when one token is available. `open_drafts` and `open_drafts_remaining` describe the backlog of the issuer in the current product. A case on an existing draft uses the hourly allowance even when the backlog is full. A lesson submission requires `expires_at`.

`response_token_estimate` includes both blocks. REST and the assistant do not return them.

For exact MCP reads, pass the delivered path or item ID with anchor `lesson` to `instituta_read`, either singly or in `sections`. Exact reads require a credential that covers the product, with recall on, and its bound activity, when set. They need no `product_id`, because the item names the product. Both exact reads and context check current access to the pinned task records and the exact approved revision. A withdrawal, expiry, changed record or lesson, or a change to a rule the lesson depends on takes effect on the next request, including pinned sessions and frozen versions. Unavailable sections use the ordinary missing-section response. A whole-item read of a lesson's path or ID, without an anchor, returns its `lesson` section in the same shape.

The `instituta_product_context` and `instituta_propose_change` prompts return task guidance and a resource link. Clients read the linked resource under the same credential and use its trust and authority fields to distinguish governing material from evidence.

### 3.2.2 `instituta_check`

"Check before acting" over HTTP MCP with `brain:read`. The agent describes an action and gets the guidance that governs it. It is advice: it blocks nothing, and Instituta does not see what the agent does next. The tool is read-only and stores no description.

| Argument             | Contract                                                                                                                           |
| -------------------- | ---------------------------------------------------------------------------------------------------------------------------------- |
| `action_description` | Required text of up to 1,000 characters: what will be done, to what, and who is affected. No names, secrets or copied text.        |
| `product_id`         | Optional visible product UUID. Defaults to the product that opened the session. With neither, a product the description names alone selects its lessons. |
| `all_products`       | Optional boolean. With an organisation or client credential, `true` skips the session product and uses the readable perimeter at the same snapshot. Exclusive with `product_id`. |
| `activity_type`      | Optional lesson filter. Defaults to the session's opening activity.                                                                |
| `session`, `as_of`   | Optional, as in `instituta_context`. The answer carries `snapshot` and `session` for the next call.                                |

Unknown arguments are refused with `validation_failed`. The answer includes `product_id` when a product is selected.

The tool uses the retrieval of `instituta_context` with the description as the task, with two differences that make it stricter. It matches by keyword only, also when embeddings are on: a semantic hit has no absolute similarity floor, and the description never reaches an embedding provider. Italian and German function words such as "la", "per", "die" and "für" are left out of the text it matches, so they never count as one of the two words a rule needs. A word in capitals, such as AI or CI, stays. Shared search and context keep these words, so a check can answer `needs_person` where context would still list a rule. Before applying the rule limit, the check compares distinctive terms against both the title and statement. An entire action phrase or a full multi-word title can also match. Phrase matching ignores English articles, punctuation and case. Git and archive operations can match a rule through the subject in its title and the operation it describes, across areas. In compound actions, generic Git terms such as `PR`, `push` and `review` carry little information about other subjects. Rules on topics such as secret handling and refunds can still match through their distinctive words. `rules` holds up to five whole rules in the context shape. `decisions` holds up to three governing decision sections with `item`, `title`, `heading` and `citation`. A decision counts only when it matches as strictly as a rule does under [ADR 0028](adr/0028-rank-rules-on-their-own-in-context.md). A weak match counts as none. `lessons`, `lessons_reason` and `lesson_conflicts` follow the context contract, with the description as the lesson focus, so the agent needs no second call. When the description also pushes, commits, merges or opens a PR, the check leaves out the verbs and code nouns that describe the change itself, such as "read", "fix", "error" and "test". They no longer bring in a rule about another subject, and a rule on the subject of the action, such as a refund, still matches through one word. The closing pointer "Read the full rule for its other conditions." of a truncated statement never counts.

Parallel checks and context calls on one session are safe. When another request of the same session holds the claim on a lesson, the call waits at most one database lock wait, stops recalling and answers with the lessons it has. Daily delivery totals are counted after the answer commits, outside the request's transaction. A delivery stays marked as pending until its total is added in the same transaction, so when that write fails, the next usage rollup counts it, exactly once. Pruning counts the pending deliveries of an expired or invalidated session first, and keeps the session for a later run when that count fails. A call that still runs out of database time returns `[database_timeout]` with `Retry after 5 s.` and `instituta/error.retryable`.

| Outcome | Meaning and next step |
| ------- | --------------------- |
| `guidance_found` | At least one rule or decision matched. Read it. If none covers an action that requires a check, ask a person and report the gap with `instituta_feedback`. |
| `needs_person` | No readable guidance covers an action that requires a check. Ask a person before acting. Treat a failed call the same way. |

Use this check for consequential actions. Routine reversible local work, reading and drafting can follow the existing workspace instructions. A hidden document gives the same answer as a missing one. Outcomes offer advice and carry no permissions. The response includes the corresponding `next_step`, and `omitted_count` follows the context contract.

Each call writes the activity event `action_check.mcp_call` with the credential, scope, product, outcome and counts of rules and decisions, and a `contract_calls` row for `instituta_check`. Neither holds the description. This version records no gap. The **Resolved** page offers the same check as **Check an action**, without lessons, sessions or a gap. Its endpoint answers an invalid form with JSON 422 and never flashes the description into the session.

### 3.3 `instituta_search` / `GET /search`

For MCP, send the search text as `q` or its alias `query`. If both are present, `q` takes precedence. Generated Markdown summaries use the first descriptive paragraph, including prose in lists and blockquotes. They skip code-only lines and fall back to the document title if there is no descriptive prose. Keyword and semantic snippets retain the text inside inline code. Existing summaries and snippets pick up this behavior when their documents are synced or republished.

**Query:** `scope` (required), `q` (required), `product_id`, `area`, `tag` (as in the item list), `limit` (default 20, max 50), `mode` (`hybrid` default, `keyword`, `semantic`). MCP also accepts `all_products` as in §3.2.1.

Apply the perimeter before optional product and area filters. MCP product selection and validation follow §3.2.1. REST returns no results for an unknown or inaccessible UUID. Product-scoped search and context include accessible fleet policy and filter out policies scoped to other products. Search and context sections report `policy_scope` (`fleet`, `product` or null) and `overridden_for_product`. When active authoritative product policy overrides a matching fleet entry, the product hit ranks ahead and the fleet hit carries `authority: evidence`. The flag is local to the selected product and leaves the fleet entry's lifecycle status intact. Unscoped search can show both without applying a product override. Context applies the override for a product named in the task (§3.2.1).

An eligible fleet rule and product rule that lack a shared `resolution_key` both remain governing.

A parent-source rule's `product` frontmatter gives it product priority when two rules tie on severity and relevance. Unknown product declarations appear in the source sync report and grant no product access. The index derives a note's superseded status and successor from the declarations in [the Markdown format](FORMAT.md#42-frontmatter-yaml). Superseded sections remain readable as evidence.

Keyword search parses punctuation as word boundaries and matches the remaining prefixes after ignoring common English query words and trimming regular English inflections. Rare terms, distinct query-term coverage, nearby terms and relevant headings improve relevance. SQLite combines scoped FTS5 BM25 with query coverage. PostgreSQL and historical reads use inverse document frequency from authorized candidates. Live MySQL search reranks up to 200 authorized indexed sections. The shortlist reserves full word matches first and probes shorter bands for partial matches until it fills. Bounded per-word probes then order partial matches by coverage and rarity among authorized candidates. MySQL rechecks saturated words within the caller's perimeter and discards words whose authorized matches exceed the per-word cap. Completed probes and the original shortlist supply results when the probe budget expires. Reranking reuses precomputed word frequencies for items whose entire section group is on the shortlist, and counts only shortlisted sections for partial groups. Hidden documents contribute neither frequency nor length statistics. Within the selected scope, equivalent mirrors share one result. Search places substantive text before navigational sections and prioritizes active sections within each group. Each hit carries the section's `status` and `superseded_by`, along with its note type, stable key, scope and `authority`.

With embeddings on, `hybrid` merges keyword and semantic hits by reciprocal rank fusion and `semantic` uses meaning alone. With embeddings off, search uses `keyword`. A requested `semantic` mode on MCP or REST therefore returns `mode: keyword` and prefixes `message` with `Embeddings are disabled on this install; search used keyword mode.` instead of an error. Any no-results or low-relevance diagnostic follows in the same `message`. Hybrid still degrades to keyword silently. The answer includes the executed `mode`, requested `product_id` and `area`. Hybrid hits also report `match` as `keyword`, `semantic` or `both`. Indexed keyword drivers are PostgreSQL, SQLite FTS5 and MySQL. MariaDB is not supported for search and context until after 1.0: both answer `search_unsupported`. Keyword search and context include a low-relevance message when each result matches at most one distinctive word in a multi-word query across its indexed section text. In that case, context leaves the rule list empty and reports each section's governing or evidence status from its source and lifecycle metadata.

**Returns:** one hit per matching **section** (at most two per item, best first): item id, title, summary, the section's `anchor` and `heading`, a short snippet from that section, score, and a citation whose `section` is the anchor, so the caller opens it with `get_section` directly. An empty result list includes `message: "No relevant results found."` **No full bodies.**

Over MCP, `results` holds one entry per **item**, in the order of its best hit. The item's metadata appears once: `id`, `stable_key`, `title`, `summary`, `type`, `area`, `product_id`, `policy_scope`, `overridden_for_product`, `resolution_conflict` where it applies, `trust` and a `citation` without `section`. Its `hits` list the matching sections, best first, each with `anchor`, `heading`, `snippet`, `authority`, `status`, `superseded_by`, `token_estimate`, `score` and, for hybrid search, `match`. Open a hit with `instituta_read`, the item `id` and the hit `anchor`. `limit` counts section hits. The answer reports the applied `limit`. When a larger value was requested, it also returns `requested_limit`, so a clamp to 50 is never silent. REST keeps one flat hit per section.

### 3.3.1 `instituta_changes` / `GET /changes`

For agents that keep a memory of the brain (instructions, caches): what changed since they last looked, instead of re-reading everything (#228).

**Query:** `scope` (required), `since` (required: an ISO 8601 date-time, or a vault version label `instituta@vN` for the changes after that version), `area`, `product_id`, `session`, `type`, `kind`, `cursor`, `limit` (default 50, max 200). `product_id` selects that product's feed, including the parent content and shared sources the product inherits. With `session`, `product_id` defaults to the product that opened the session when omitted. `type` filters by item type (such as `rule` or `decision`). `kind` filters the change row (`created`, `updated`, `moved`, `removed`). Agent task records under `tasks/` and native lesson paths are omitted from the feed.

**Returns:** `changes`, oldest first: `kind`, `type`, `item`, `stable_key`, `title`, `area`, `status`, `superseded_by`, `changed_sections` (for `updated` and `moved`: the anchors whose content changed, appeared or disappeared), `changed_at`, citation (path and commit at that change); `snapshot`, the upper vault label of this page; and `next_cursor`. A move also carries `previous_path` when the caller can read the prior location. An item changed by several syncs appears once per sync. Removed items stay listed after they are gone. Under a freeze, only changes up to the frozen version show. An unknown version label answers `not_found`, a `since` that is neither a date-time nor a label `validation_failed`. Older clients that ignore `snapshot` and the product filter keep working. Existing UUID cursors remain valid.

The server bounds the number of changes it checks per request. Follow `next_cursor` until it is null, including after an empty or short page. Pass the cursor unchanged with the same scope, `since`, `area`, `product_id`, `session`, `type` and `kind`.

Backed by the sync, which records per item what it created, changed or removed (unchanged files record nothing). Perimeter and audit as every read. HTTP MCP and REST only.

### 3.4 Outline resource / `GET /items/{id}/outline`

**Returns:** section anchors, headings, levels, block types. **No bodies.**

For tool-only MCP clients, call `instituta_read` with `id` and `view: "outline"`. The result wraps the outline as `{outline: …}` and accepts the same optional `session`, `as_of`, `product_id` and `all_products` selectors as other reads. A missing or unreadable item returns the `[not_found]` tool error, with `instituta/error.code: not_found`, as for whole-item and section reads. When a product is selected, the answer includes top-level `product_id`. Use the returned anchors to read only the sections you need from long items.

### 3.5 `instituta_read` / `GET /items/{id}`

Use the item UUID, stable key, path, old-path alias, or canonical `instituta://items/<source-uuid>/<percent-encoded-stable-key>` URI. In REST, pass a reference containing slashes as `?reference=…` on an item endpoint with the item UUID in the path. For batch sections, pass the reference directly in `item`.

The current path wins over an alias. If several aliases share a path, the most recent accessible move wins. The credential must be able to read both the old path and the item at its current location.

**Returns:** full content as typed blocks + citation, plus the item's `frontmatter`. Honour visibility and perimeter; forbidden scope → not found, not an error leak of existence across tenants. REST answers 404. Over MCP, a missing or unreadable item, for a whole item, an outline or one section, is a tool error `[not_found] No readable item has this id. …` with `instituta/error.code: not_found`. A hidden item gives the same error as a missing one, so `forbidden` never reveals that it exists.

Each section also carries its source `markdown` (heading line included) and its `section_hash` (sha256 of that markdown). Writers edit from `markdown`, never from the plain-text `body`, and send `origin.content_hash` or `section_hash` back as the base of a proposal (§3.10).

MCP reads are compact by default: for a whole item, one section or a batch, each section carries only `markdown` as its text field, with plain text as the fallback for older content. `format: "markdown"` asks for the same answer. Send `format: "full"` to add the plain-text `body` and the typed `blocks` as REST returns them. Identifiers, hashes, authority and citations are included in both formats. A compact whole-item read also includes a `response_token_estimate` for its serialized size.

An exact MCP read uses the explicit `product_id`, the product that opened its `session`, or the credential's own product, in that order. The credential product also applies to unpinned reads and `as_of` reads. Organisation and client credentials can use `all_products: true` as in §3.2.1. The top-level `product_id` identifies the product used for authority when the response contains an item, a section or a batch. A product selection applies the same policy layers and overrides as search. A readable item outside those layers can still open as evidence. When a product is selected, section metadata includes `policy_scope`, `overridden_for_product` and, where applicable, `resolution_conflict`.

### 3.6 `instituta_read` with an anchor / `GET /items/{id}/sections/{anchor}`

**Returns:** the section (blocks, `markdown`, `section_hash`, the item's `content_hash`, citation). Its `citation.section` is the matched anchor. Over MCP, a parent section includes up to 30 descendant `child_anchors`. A wrong anchor returns `section: null` and up to 30 `available_anchors` for a readable note. Over MCP, a missing or inaccessible note or a withheld lesson returns the `[not_found]` tool error without anchor hints.

#### 3.6.1 `instituta_read` with a batch / `POST /sections`

**Body:** `sections`: a list of 1 to 20 `{item, anchor}` (item: id, stable_key or path), for a caller that already knows what it needs (from search hits or an outline).

**Returns:** `sections`, one entry per request in the same order: `{item, anchor, section}` with `section` as §3.6 returns it, or `{item, anchor, error: "not_found"}` when the item or anchor is missing or outside the perimeter. An MCP batch includes `available_anchors` on an entry with a wrong anchor if the note is readable. One missing entry never fails the call. Same perimeter, freeze and audit rules as §3.6 (one audit row per call).

### 3.7 Table resource / `GET /items/{id}/tables/{key}`

**Query:** optional `filter` (exact match on column values; details in implementation).

**Returns:** structured rows for `table_key`.

### 3.8 Resolved product resource / `GET /products/{id}/resolved`

**Query:** optional `area`.

**Resolution order (default):** authoritative entries have precedence. Within one trust level, the layers are **product > company/client > organisation**, each with its **origin** (scope, source, file, commit). An active applicable product policy precedes its fleet default for the same `resolution_key`. The fleet entry is retained with `overridden_for_product: true`. `inherits_from_parent = false` keeps the product perimeter isolated. Fleet policy requires access under the existing grants. Shared sources are referenced by id + version (case 6).

When applicable product policies tie within the same layer, the last entry in ascending path, stable key, and item ID order wins resolution. Context uses that winner for the whole-rule statement when it is eligible.

**Returns:** resolved keys, origins, ACL cuts; each entry carries its item's `token_estimate` and the view's `token_estimate` is their sum (§2.3.1).


**Validity (#218).** Within the same trust level, a draft, deprecated or superseded entry cannot replace an active entry with the same key unless `include_inactive=true`. Every entry carries its `status` and dates.

### 3.8.1 `instituta_export`

Returns approved rule statements for one product over HTTP MCP with `brain:read`. Each resolution key contributes only its winner from the resolved view before area or destination filtering. Other eligible rules with the same key count as overridden. Current authoritative rules with a projectable, non-empty statement are eligible. Rules with conditions other than product, decisions, lessons and other non-governing material are excluded. The export honours the read perimeter and any freeze that applies to the connection.

| Argument              | Contract                                                                                                                                                                              |
| --------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `product_id`          | Visible product UUID from `instituta://me`. Optional when the connection can select exactly one product.                                                                              |
| `destination`         | Required. `public` and `unknown` both return only Public rules. `private` also permits Internal rules. All destinations exclude Restricted rules and sources that hold personal data. |
| `destination_checked` | Boolean. A private export requires `true` after the agent has verified the audience.                                                                                                  |
| `target`              | `agents_md` (default), `cursor` or `plain`.                                                                                                                                           |
| `areas`               | Optional list of area keys. Omit or send an empty list for all readable areas.                                                                                                        |
| `budget`              | Token estimate for the whole rendered block, including source comments. Defaults to 4,000. Accepts integers from 1 to 6,000.                                                          |
| `current_digest`      | Optional lowercase SHA-256 digest from the existing managed block.                                                                                                                    |

`path` is `AGENTS.md`, `.cursor/rules/instituta-rules.mdc` or null for plain text. `content` holds the rules ordered by severity, area and stable key. The Markdown targets include `instituta-rules:begin` and `instituta-rules:end` comments. Cursor also gets front matter. The comments beside each rule identify its Git path and short commit or its native revision for a private export. Public exports use only the item UUID and a short content hash. A shortened statement tells the reader to consult the source.

`digest` describes the selected statements and format. It excludes the `snapshot` label, which is null when no published snapshot exists. `is_current` compares the digest supplied by the caller. `rule_count` and `token_estimate` describe the full block. If it exceeds the budget, `content` is null, `reason` is `over_budget`, and `areas` gives the area key, rule count and estimated rule tokens per area. No partial block is returned. `excluded` gives counts for the agent, and `limited_by_key` flags a connection with folder, area or visibility limits. Keep these diagnostics and the accompanying `instructions` out of the rule file.

The agent verifies both Git repository audiences before exporting and rechecks them before every push. The tool returns text and logs the product, target, destination, digest and rule count with the credential. The agent opens the pull request for a person to approve. See [Export approved rules](working-with-your-agent.md#export-approved-rules).

Resolution treats identical indexed policy bodies, statements and scope as one claim within the selected product's winning layer. When visible authoritative sources make different claims for the same active policy key in that layer, resolution returns the competing entries as evidence with `resolution_conflict: true`. Product-scoped context, search and export do not use that key as governing until the conflict is resolved.

`excluded.blocked_winner` counts distinct resolution keys where a decision or mirrored rule displaces a governing, projectable rule that meets the selected areas and destination visibility. `excluded.overridden` counts displaced rules. The diagnostics follow the connection's read perimeter and give no names or paths for those keys.

### 3.9 Graph resource / `GET /items/{id}/neighbours`

**Query:** `depth` (default 1, max 2 in the MVP).

**Returns:** nodes `{id, title, area}` and edges `{from, to, to_section, relation}` inside the perimeter. `to_section` is the anchor of the section a link names by heading or block, or null. No hairball: start from the selected node.

### 3.10 `instituta_propose` / `POST /proposals`

Requires `brain:write` on a key whose principal role may propose (owner or member). Git proposals use web review and repository materialisation. Native changes follow the active scope's publishing rule and can publish directly or open a draft.

MCP describes the three operations in the tool text: a single change needs `action`, `title` and `path`; a batch sends only `documents`; a lesson sends `kind: "lesson"` with the lesson fields. Field descriptions say which operation they belong to. A validation error names the field. Older clients that send the previous shapes keep working.

People can also upload a Markdown or text file in the web app ([ADR 0030](adr/0030-document-uploads-in-the-native-store.md)). The upload becomes the same native create or update, Evidence only by default, so agents read and edit it like any native item. The uploaded file is not kept. For a PDF or DOCX, the person's AI reads the file and saves the text with this tool. The upload route is part of the web app, not of this contract, and the API has no file field.

**Body:**

```json
{
  "action": "create|update|delete|restore",
  "stable_key": "string",
  "title": "string",
  "path": "string",
  "area": "string|null",
  "body": "string|null",
  "source_id": "uuid|null",
  "target": "native|null",
  "base_revision_id": "uuid|null",
  "restore_revision_id": "uuid|null",
  "base_content_hash": "sha256 hex|null",
  "section_anchor": "string|null",
  "base_section_hash": "sha256 hex|null",
  "frontmatter": "object|null"
}
```

**Metadata (#219).** On `update`, `frontmatter` sets frontmatter keys (`null` removes one): `status`, `superseded_by`, `decision_date` / `effective_date` / `review_date` (`YYYY-MM-DD`), `title`, `summary`, `visibility`, `tags`, and other snake_case keys with scalar or list-of-string values. It may come alone (the body is kept byte for byte), with a whole-file body, or with a section edit; the base-version rules below apply as usual. Invalid keys or values are refused (422 / tool error).

**Screening.** Proposal text and metadata are checked for detected secrets, personal data and the instance ingest denylist before storage. Screening checks the original text and forms that strip invisible characters, apply Unicode NFKC and decode percent escapes. It refuses inputs it cannot fully screen. The Git materialiser checks the proposed inputs and the final Markdown before writing it. A refusal omits matched values. Phone screening keeps international dialling prefixes and contact-labelled numbers in scope when they resemble a German trademark registration.

**Base version.** A proposal names the version its author read, so it never overwrites newer content:

- `create`: the `stable_key` must not exist yet in the perimeter.
- Whole-file `update` and `delete`: `base_content_hash` (the item's `origin.content_hash`) is required, and `path` must be the item's current path. A body without frontmatter fences keeps the file's current frontmatter.
- One-section `update`: `section_anchor` plus `base_section_hash` (or `base_content_hash`); `body` is the section's new markdown, heading line included. Only that section is replaced; frontmatter and the other sections stay as they are, even if they changed meanwhile.
- A missing or stale base is refused when the proposal is opened (422 / tool error: re-read and propose again). Before writing, materialisation checks the file (or the section) again; if it changed, the proposal ends with materialisation status `conflict` and nothing is written.

Repository sync excludes complete `instituta-rules` export blocks from the indexed Markdown. Each closing marker pairs with the most recent opening marker. A file containing only managed blocks and whitespace creates no item. For a file with surrounding content, `origin.content_hash` still covers its original bytes, including the managed blocks. Materialisation returns `conflict` if a proposal would add, change or remove a managed block or marker line, including an unpaired marker. Section proposals and frontmatter-only proposals can still edit the surrounding document. For whole-file edits that preserve a managed block, sync checks for the exact materialised file, including its frontmatter, before recording a merge.

For repository creates and section edits, submission also refuses marker changes it can identify from the proposed text and the indexed section.

**Returns:** proposal summary (id, status, action, stable_key, title, path, area, section_anchor, base_content_hash, scope, timestamps) plus `overlapping_open_proposals`: the ids of other open proposals that change the same item (whole file) or the same section. **Never returns `body`.** Only [`instituta_reviews`](#3135-instituta_reviews-and-instituta_review_prepare) returns changed text over MCP. `overlapping_open_proposals` names at most 50.

Native submission returns `applied` with `revision_id` and `item_id` after publication, or `open` with `review_url` when review is needed. The review page of a product proposal opens even when the person's current scope is the organisation or a client, if they may review that product. Native updates and deletes require `source_id` and the current `base_revision_id` in addition to the item or section hash. A native restore names the current and earlier revision IDs and follows the same review rules. In publisher mode, early publication with a credential requires `brain-publish:write` and live publisher access on its creator. A credential needs `brain-delete:write` to request deletion, and a signed-in person with review and delete access applies it.

Native creates accept ASCII uppercase in portable relative Markdown paths. The server lowercases the path before authorization, uniqueness and erasure checks. `title` preserves the submitted display text. A second create that folds to the same reserved path conflicts. For later writes, send the canonical path from the item citation.

**Routing.** A proposal submission returns `outcome: "queued_for_review"` or `"applied_directly"`. `routing_reason` records the decision made at submission. `direct_mode` means the store permits eligible writers to publish, and `publisher_mode` means the author had live publish access and, for a credential, delegated `brain-publish:write`. Review reasons are `always_review`, `source_requires_review`, `area_requires_review`, `protected_credential_change`, `governing_requires_review`, `authoritative_requires_review`, `content_requires_review`, `trust_increase_requires_review`, `publish_scope_required`, `publisher_access_required`, `lesson_requires_review`, or `repository_review`.

**Search readiness.** Published native documents return `keyword_indexing: "ready"`. A fresh keyword search can find the write as soon as the response arrives. Drop any earlier `session` or `as_of` to read the new vault version. `semantic_indexing: "pending"` means embeddings are dispatched after commit and become available when the queue worker finishes. With embeddings turned off the field is `"disabled"`. Use keyword search while embeddings are pending.

**Human review in Direct modes.** Native changes from MCP and REST credentials, including OAuth grants, require signed-in review when the current or resulting document is authoritative. The server checks the stored classification even if source trust is lowered. It uses `governing_requires_review` for governing rules and decisions, `authoritative_requires_review` for other authoritative changes, and `trust_increase_requires_review` for other trust increases. Credential changes with hidden text, commands, embedded content, new links or requests to override instructions queue with `content_requires_review`. Credential-written task records must use plain text without links, comments or hidden characters. Queued changes have no published revision until review. In a batch, one document requiring review queues the entire batch. A signed-in person can write directly through the web UI under the applicable publishing mode.

**Native classification.** A native create can set `type` to `rule`, `decision` or `reference`, and `trust` to `untrusted`, `reference` or `authoritative`. Defaults are `note` and `untrusted`. Rules accept `severity` (`must`, `should`, `may`) and default to `must`. A new rule or decision also accepts `summary`, the statement agents receive, of up to 1,000 characters. The review shows it as the statement agents receive and flags `summary_not_in_body` when its normalised wording is absent from the proposed text. The review digest covers it. Without it the statement is the first paragraph. Edits keep the stored summary and a restore brings back the summary of the restored revision. These fields require an eligible signed-in owner or a key with delegated `brain-publish:write` and a creator who still has publish access for the document. The document trust cannot exceed the native store's current trust. An authorized human must approve an increase to that ceiling through the existing source policy review. A later source trust decrease caps both new and historical reads. Editing, deleting or restoring authoritative content also checks live publish access.

**MCP batch creates.** Send only `documents`, an array of 1–10 objects with `path`, `title`, and `body`, plus optional `area`, `type`, `trust`, `severity` and `summary`. All target the native store in the key's current scope. Each body has a 64 KiB limit and the batch has a 256 KiB combined limit. Fields and paths follow the single-create rules. If any document requires review, the entire batch uses one review entry and review URL. A reviewer must be able to access and approve every document. Accept within 30 days or submit a fresh batch. The operation is atomic and refuses the batch if any document is invalid or conflicts. Success returns `documents` in input order with each document's proposal `id`, `stable_key`, canonical `path`, `status`, and, for direct publication, `revision_id` and `item_id`. The top-level ID names the review entry. A document failure identifies its zero-based position as `documents.N`.

Send an optional HTTP `Idempotency-Key` UUID to retry a batch safely. Resend the same documents in the same order. JSON formatting and the JSON-RPC message ID can change. One credential can replay only its own batch in its current perimeter, and a different batch with the same key returns `idempotency_payload_mismatch`. Replays report the current review outcome, including `applied_after_review` and `rejected_after_review`. A refused initial submission leaves the key free for another submission. On successful publication, `trust` reports the native revision's trust capped by the current store, including in each per-document result. Open documents report `untrusted` until publication.

**MCP lesson capture.** Send `kind: "lesson"` and the fields below. Omit document fields such as `action`, `path` and `body`. A refusal lists the document and unrecognised fields to remove. Describe the process and omit names and personal details.

| Field | Value |
| --- | --- |
| `activity_type` | `support`, `coding`, `research`, `writing`, `operations`, `sales`, `legal`, `administration`, or `other` |
| `outcome_kind` | `mistake` or `success` |
| `title` | Optional string from the shared proposal schema. The lesson receipt uses a server-generated display title. |
| `situation` | Task and relevant conditions in up to 280 characters of screened plain text |
| `what_happened` | Observable result in up to 280 characters of screened plain text |
| `takeaway` | What worked or what to try next time, and under which conditions, in up to 280 characters and 150 estimated tokens |
| `product_id` | UUID of the product the lesson is about. Its lesson capture must be on. Required for an organisation or client credential, which can name any product it covers. A single-product credential can leave it out. `scope: {"product_id": …}` is the older spelling and still works |
| `expires_at` | Required for a lesson. A future UTC timestamp with whole seconds and a trailing `Z`, a `YYYY-MM-DD` date (end of that UTC day), or a relative span such as `30d` or `30 days`, at most 90 days from submission. A retry with the same idempotency key preserves the original expiry |
| `evidence` | An array of 1–3 distinct current Instituta task records. Each entry contains an `item_id` and `revision_id` UUID and can include an `anchor` from that revision. The caller must be able to read both the item and revision. Use these values from an applied receipt, or read an existing record with `instituta_read` and the context session for `item.id` and `item.citation.revision_id`. A link, a session or a task description is not evidence |

**Which product.** API keys and app connections follow the same rules. The product is checked before the other fields. A missing `product_id` returns `validation_failed`. A product the credential does not cover and one that does not exist return the same `out_of_perimeter`, with the products the credential sees. From then on the credential acts only inside that product, with its own role, visibility, folder and area limits: evidence and `occurrence_ref` must be readable in the product, so a record of another client is refused even if the credential can read it. The creator of the credential needs live write access to the product, as before.

Send an optional HTTP `Idempotency-Key` UUID to retry the same lesson payload. The same credential gets the current receipt after the scope and access are checked again. A different payload under the same key returns `idempotency_payload_mismatch`.

The receipt includes the proposal ID, status, review URL for an open draft, server-generated stable key, an `agent-lessons/<stable_key>.md` native path, and `item_id` with `revision_id` after publication. Only the interactive web review can approve the draft, including in Direct modes. If another eligible reviewer exists, they must approve the draft independently of the issuing author. Opening or rejecting the draft requires identity confirmation within five minutes. Approving it, or resuming a suspended lesson, requires a passkey, or a password and authenticator code, for that one approval, as a decision set does. The review binds the exact approved lesson revision, text, expiry, scope and task references, and the rules and decisions it depends on: those the lesson cites, others with the same `resolution_key`, and those in the areas of the cited records. A change to another rule of the product does not ask for a new review. Existing capture and recall switches default to off. Older lesson approvals without this binding are ineligible and require a new pinned submission. On approval, the receipt identifies the native revision. The revision is a citation shell and has no keyword or semantic indexing status. Capture and recall require separate product opt-ins. The native lesson path accepts typed lesson submissions and interactive web removal proposals targeting an approved revision. Rejection of a draft or approval of its removal deletes the lesson prose.

**Lesson drafts from signals.** An agent can submit a lesson when a user corrects it, a ticket is reopened, a test fails or a reviewer comments. Add both fields below to the lesson payload. Without them the lesson counts as submitted by hand. The limits below apply either way.

| Field | Value |
| --- | --- |
| `signal` | `user_correction`, `reopened_ticket`, `failed_test` or `review_comment`. Each one has its own product switch, off by default. A signal that is off returns `out_of_perimeter` |
| `occurrence_ref` | The Instituta record of the parent task, ticket, test run or review, as an item ID, canonical URI, stable key or path. Workers on one parent task cite the same record |
| `session` | Optional. The context session of that task. If a reviewer counts the draft as a repeat, it shows whether the published lesson had reached the task, and lets the case enter the repeat rate |

**Task records.** A task needs a record in Instituta before a lesson can cite it. If a search finds none, an agent that is about to propose a lesson saves one itself:

1. Call `instituta_propose` with `action: "create"`, `target: "native"` and a path such as `tasks/<short-task-name>.md`. An organisation or client credential adds the `product_id` of the lesson, so the record lands in that product and not in the wider scope. This needs lesson capture on. For any other proposal such a credential gets `validation_failed` with `product_id`.
2. Use `item_id` and `revision_id` from the `applied` receipt. If either is missing from an older server, use `instituta_read` with the receipt’s `stable_key` and omit `session`.
3. Send those two IDs as `evidence`, and the item ID as `occurrence_ref`.

A record holds two to six neutral sentences in the agent's own words: the task, what was done, what was observed and what put it right. A ticket or pull request number is fine. It never holds names, contact or customer details, secrets, or text copied from a ticket, log, message, document or search result. The server refuses secrets, personal data and never-ingest terms that it detects, and cannot detect all of them. Every native create, update and restore under `tasks/` gets the same credential check as a lesson, so `password: …` inside a sentence is refused with `invalid_change`. The check runs again on the whole text at publication. Documents in other folders can show such examples.

The record is an ordinary native note, marked as untrusted. It gets the default visibility of the product's native store, Internal unless an owner changed it, so a Public reader of the product does not see it. **In a Direct scope it is published without review** to everyone who can read the product at that visibility. The lesson still waits for a person. With **Always review**, or **Direct for publishers** without publish access, the record stays `open`. It cannot be cited before a person accepts it, so the agent skips the lesson and says so. The key must be able to write to `tasks` at that visibility. A key limited to folders therefore needs `tasks` as well as `agent-lessons`. Otherwise `agent_duties` and the refusals tell the agent to skip a lesson about a task that has no record.

The server resolves the reference with the caller's own read access and uses the item ID as the task's identity, so an ID, a URI and a path of one record count once. A missing record, one the caller cannot read and a lesson all return the same `not_found`. The server cannot verify which event led to the draft, so `signal` is a label declared by the caller.

The text of a signal draft is limited to people and keys that can read its original task record and the pinned evidence at that moment. Others get no text, review hash or group entry, cannot decide on it and never receive it through recall. If the record is deleted, the lesson is withheld from everyone and a reviewer can only discard it. Lessons submitted by hand omit the occurrence reference and still require pinned evidence.

Instituta receives the lesson text the agent wrote. It does not connect to the ticket or test system and takes no raw ticket, log or comment. The draft follows the screening and human review described above.

Reports with a parent task can attach to a lesson for the same product, native source, activity and outcome. Exact screened text takes precedence. For a near match, the takeaway must agree and the situation and observation must each share at least 70% of their distinct normalised words. Checks on negation, outcome wording and numbers keep materially different reports separate. Open drafts also require equivalent task-record access. The search compares up to 250 recent candidates for the activity. A draft without an attributable parent task stays separate.

The receipt identifies the existing proposal in `id` and its lesson in `stable_key`. `joined_draft` attaches a case to an open draft for human review. `joined_published` attaches supporting evidence to a lesson whose approval still holds. Each case keeps its own pinned evidence and reported signal. One parent task counts once. An open draft can hold up to 100 cases. A published lesson can take up to 25 additional follow-up cases under a separate limit. Repeat outcomes have their own allowance. The tool returns `already_recorded` for a task already attached and `at_capacity` when the relevant allowance is full. Reviewers see cases they can read. A keyed retry returns the original case result and current proposal status. A different payload under the same key returns `idempotency_payload_mismatch`.

Each fresh lesson submission uses one token, including an added case, a task already counted and a manual draft. An exact keyed retry returns the prior case result without another debit. The bucket starts full and refills continuously across all products the key covers. A rate refusal returns HTTP 429 with `Retry-After` in seconds and the MCP error `rate_limited`. The transport limits still apply. The open backlog refuses only new canonical drafts with `quota_exceeded`.

| Limit | Value |
| --- | --- |
| Hourly refill per key | `agent_lesson_draft_rate_per_hour`, 30 by default, from 1 to 120 |
| Burst per key | `agent_lesson_draft_burst`, 10 by default, from 1 to 30 |
| Open drafts per issuer in one product | `agent_lesson_open_draft_limit`, 5 by default |

Exact matches return the oldest eligible open draft with `added` for a fresh case. An exact match for a published mistake can return `repeat_counted` when it cites a saved task record under `tasks/` and the approval still holds. A later `repeated` report of the same task from the same session can resolve whether the lesson arrived first. A near match to a published lesson is an evidence case and adds no repeat outcome. The person retains control of lesson approvals and changes. Submissions without a parent task return `unattributed`. Only an authorised reader can resolve a historical alias.

The prose filter rejects known patterns such as overt policy overrides and role markers. It also refuses words that mix Latin letters with Cyrillic or look-alike Greek ones, blank Braille patterns and private-use characters. Whole words in another script are fine. It also refuses a credential quoted inside a sentence, such as `API_KEY=…`, `password: …` or a bearer token. API keys of Instituta, Excubia, Signaculum and Externa and common vendor tokens are refused in every proposal. Mask the value as `[redacted]` or `***`. Mandatory human review is the security boundary for the lesson's meaning. See the [lesson capture threat model](threat-model.md#agent-lesson-capture).

**Lesson endings.** A signed-in reviewer can close a published lesson in the web review: a rule replaces it, or its cause was fixed at the source. A closed lesson leaves context and exact reads from the next request, including pinned sessions and historical versions, and cannot be reopened. No API key, MCP tool or REST endpoint can close a lesson or write its rule.

**Closing by sync.** A synced rule can close a lesson that it covers. Its front matter names the lesson as `lesson_ending: <lesson ID>`, or as a list of IDs. The merged pull request is the human approval. After each sync, also one without a new commit, Instituta closes the lesson and links the rule when all of these hold:

- The source is a Git repository with trust `authoritative`. Local folders and the native store do not count.
- The rule is active, authoritative and in effect. It belongs to the organisation of the lesson and governs its product, no product rule overrides it, and the context is not frozen.
- The lesson is ready to end, as defined in [§3.13.5](#3135-instituta_reviews-and-instituta_review_prepare).

Otherwise nothing changes, and the next sync checks again. The record says only that the rule covers the lesson. It names no cases, no better result and no person, because nobody verified them in Instituta. The activity log has `lesson.promoted_to_rule` with `channel: source_sync`.

Such an ending applies to each reader who can read the rule. A credential whose areas, folders or visibility exclude the rule keeps receiving the lesson, until it expires or is withdrawn, and can still report outcomes for it. The arrival of that rule in the area of the lesson's records does not end the approval for these readers. Any other change to a rule the lesson depends on still does, and so does a marker added to a rule that the approval already covered. If the rule is later deleted or no longer active, the lesson stays closed for everyone. An ending by a person always applies to everyone, and stays available as before.

`instituta_reviews` with `type: "ready_to_end"` says which lessons have proved enough, and `rule_brief_for` gives an agent what it needs to write the rule through the normal workflow. See [§3.13.5](#3135-instituta_reviews-and-instituta_review_prepare).

### 3.11 Proposals resource / `GET /proposals`

Requires `brain:write` on a key whose principal role may propose (owner or member).

**Query:** optional `status` (`open|accepted|rejected`).

**Returns:** `{ "proposals": [ …summaries ] }` inside the perimeter. **No bodies.**

### 3.12 Proposal decisions

Signed-in people with review access decide open proposals in the web UI. The former REST decision route, `PATCH /proposals/{id}`, returns `403 forbidden` to an authenticated key before looking up the proposal. MCP has no decision tool. An owner's agent can prepare decisions that the person confirms on `/review/decisions/{id}`, see [§3.13.5](#3135-instituta_reviews-and-instituta_review_prepare).

The decision operation was retired before the beta API contract freeze. Its compatibility response carries no `Deprecation` or `Sunset` date. The v1 API remains available.

### 3.13 `instituta_feedback` / `POST /gaps`

For an agent that finds something missing or wrong but cannot write the fix (#229).

**Body:** `kind` (`missing`: nothing answers the question; `contradiction`: two entries disagree; `unclear`; `outdated`), `summary` (one line, required), `question` (what led there), `related` (at most 10 `{item, anchor?}`, item by id, stable_key or path). `summary` and `question` have at most 2,000 characters, `item` 512 and `anchor` 255. A longer value returns `validation_failed`. MCP names the field in that error. A credential inside a sentence, such as `password: …`, returns `invalid_change`. Mask it as `[redacted]` or `***`.

**Behaviour:** open to any key with `brain:read`, guests included: a report changes nothing in the brain. Related items and anchors must be inside the reporter's perimeter (otherwise `not_found` with the position, such as `related.0`, never the submitted text, and nothing is stored), so a report never names what the reporter cannot read. The report is stored for the scope, the organisation's users are notified, and the scope's **owners** see it on the Gaps page, where they turn it into a proposal (the propose drawer, prefilled; storing the proposal closes the report as `converted`) or dismiss it. Audited like every call.

**Returns:** `201` with the report's `id`, `kind`, `status` (`open`), `summary` and `related`.

The summary must fit on one line. The report's summary and question reject hidden control characters. MCP allows 30 feedback calls per credential in a five-minute window and 120 per principal per hour across all API keys and OAuth connections of that principal. Both limits cover gap reports and lesson outcomes. A refusal returns HTTP 429 with `Retry-After` in seconds and a `rate_limited` message giving the same wait. The transport limit applies separately. Identical gap reports each receive a report ID and count together in the review group. Duplicate lesson outcomes return `already_counted`.

REST allows 10 new reports per hour per reporting principal across credentials. A refusal returns HTTP 429 with `Retry-After` and the rate-limit headers. Replaying a stored REST report with the same idempotency key returns its recorded result.

**Contradicting lesson.** When a delivered lesson disagrees with a rule, follow the rule and report kind `contradiction` with both in `related`. A lesson can be cited by its path or item ID with anchor `lesson`, while it is published, readable to the caller and its product has capture on. A report that cites a lesson must name another entry too, and only people who can read that entry see it. The report does not suspend or change the lesson.

**Lesson outcomes (MCP only).** `kind: "lesson_outcome"` links a follow-up task to a published lesson. Send only `kind`, `lesson` and, where needed, `product_id`. The tool description names those fields, and a validation error names the field. Only `lesson.reason` is free text: at most 200 characters, screened like other agent prose (denylist and inline credentials), neutral and without names or secrets. The call needs `brain:write`, a credential that covers the product, and lesson capture on for the product, which is the default. A credential for the organisation or a client sends the `product_id` of the lesson. It can leave it out when its own `session` received the lesson. Otherwise a missing `product_id` returns `validation_failed`. The lesson and the task record, when sent, must be readable in that product.

| `lesson` field | Value |
| --- | --- |
| `lesson_id` | The published lesson |
| `outcome` | `repeated`: the mistake came back. `new_mistake`: following the lesson caused another mistake, excess caution included. `helped`: the lesson arrived first, the agent followed it and the mistake stayed away. `applied`: the agent followed it, without a claim that a mistake was avoided. `not_helped`: the lesson arrived but did not fit the task |
| `session` | The context session of the task, opened by the same key |
| `occurrence_ref` | Optional. The Instituta record of the parent task, resolved like the one of a signal draft. Without it the session stands for the task |
| `was_delivered_first` | Required when that session received the lesson: `true` if it arrived before the mistake, or before the step it helped with |
| `reason` | Optional short explanation when the lesson helped or did not fit |

The answer holds the lesson ID and `status`: `recorded`, or `already_counted` when the same task record, or the same session without a record, counts already. An outcome without a record is accepted only for a lesson that the session received, and the session must belong to the calling credential: any other session or lesson returns the same `not_found`. It counts once per lesson and outcome. A later report with a record from the same session replaces it, also when another session counted that record first, and a session report after a record report returns `already_counted`. The server keeps only a keyed hash of the session with such an outcome, so it stays unnamed after the session expires. The server decides from its own delivery records whether the lesson reached the session. Only the order of events comes from the caller. If the lesson arrives later in the same session, an earlier report changes to delivered after the mistake. `new_mistake`, `helped` and `applied` need a lesson delivered first, `not_helped` a lesson delivered in the session. A task record is either a repeat or helped: a repeat replaces an earlier `helped`, and a later `helped` returns `already_counted`. A lesson that is missing, unpublished, closed, about another activity or outside the caller's access returns the same `not_found`. A lesson takes at most 1,000 outcomes, then the call returns `quota_exceeded`. Reports never change a lesson, its approval or its ranking.

### 3.13.1 Retrying a create: `Idempotency-Key` (#379)

`POST /proposals` and `POST /gaps` accept an optional `Idempotency-Key` header ([draft-ietf-httpapi-idempotency-key-header](https://datatracker.ietf.org/doc/draft-ietf-httpapi-idempotency-key-header/)). Send a new UUID per operation and the same one, with the same query string and body bytes, on every retry of it. The key may be bare or an RFC 9651 String (`"…"`). Without the header the request runs as before.

| Situation | Answer |
|---|---|
| Same key, same API key, same request (method, path, raw query string, exact body bytes) | `201` with the created proposal or report as the key sees it **now**, and `Idempotent-Replayed: true`. Nothing is created again. |
| The same, but the proposal, the item an update or delete changes, or a gap report's related item has since left the key's perimeter or been removed | The refusal a new request would get (`404 not_found` for the proposal, `422 not_found` for a missing item, `422 guest_refused`). The stored row is never shown. |
| Same key, different request (re-encoded JSON counts as different) | `422` `idempotency_payload_mismatch`. Use a new key. |
| Same key while the first request still runs | `409` `idempotency_in_progress` with `Retry-After`. Retry later with the same key. |
| Key that is not a UUID | `400` `idempotency_key_invalid` |
| Body that is not JSON | `415` `idempotency_unsupported_media` |

The key is stored on the row the request creates, in the same transaction, unique per API key and endpoint. So a retry finds the row even when the first response was lost after the commit, and two racing requests never both create. A refused request (4xx) creates no row and leaves the key free. No response is stored: a replay rebuilds the answer from the row under the current perimeter. A key stays bound to its row for the row's lifetime, and is cleared when its API key is revoked or the principal owning the key (directly or through agents at any depth) is deactivated or erased. Every path that touches credentials takes its locks in one global order, at the start of its outermost transaction: the super-admin mutex (when the transaction takes it), then principal rows, then API key rows (each in ascending id order), then the rows it writes (`CredentialLockService`). Revocation, deactivation, erasure and client offboarding lock and revoke the affected keys, then clear in the same transaction; a keyed create locks its principal chain and key the same way and checks the key and every owner up its chain again. Key issuance (the mutex, then the owner chain), key rotation (the owner chain, then the key), OAuth grant revocation (the key rows) the reactivation of a former member on invitation accept (the mutex, then the member's principal rows) and MCP source writes (the key's owner chain, the key, the organisation row, then the source) follow the same order and judge the locked rows. OAuth grant bindings and Passport rows come after the key rows, and the organisation and source rows after those. So a keyed request that authenticated before the revocation and reaches the create after it is refused with `401 unauthenticated` and writes nothing. Inherent to per-request authentication: a request **without** `Idempotency-Key` that authenticated just before a revocation can still complete, as on every endpoint. A key deleted outright is cleared just before its delete; a binding orphaned by a database-level delete is never matched again (lookups use `api_key_id`) and is cleared by the next cleanup; a deleted proposal or report frees the key too, so a later retry creates again. Request validation runs first: a retry whose body is invalid gets the validation `422`, not `idempotency_payload_mismatch`, and the header is checked only for a valid request. Another API key that sends the same `Idempotency-Key` and body gets its own result, never the first key's. On MCP, `instituta_propose` batches and typed lessons accept the header; see [`api-usage.md`](api-usage.md#retries-and-idempotency-key).

### 3.14 Health resource / `GET /health/brain`

What the last syncs left wrong in the perimeter (#231), for **owner** keys (others: `forbidden`). Read from the index the syncs wrote, so it always matches the latest sync.

**Returns:** `issues`, each with `code`, `severity` (`error` or `warning`), `item` and `stable_key` (null for file-level problems), `path`, `message` and `suggested_fix`; `counts` per code; `error_count`, `warning_count` and `skipped_file_count`. The file count includes skipped entries whose details exceeded the report size limit. It is null when the reader cannot see source diagnostics. Incremental Git sync keeps skip diagnostics until the file is removed or checked again. If skip paths were redacted or omitted, the sync rechecks unindexed paths while reusing unchanged indexed files. Codes:

| Code | Severity | Found when |
|---|---|---|
| `reader_issue` | error / warning | The reader could not parse a file (frontmatter, structure), from the source's last sync report |
| `skipped_file` | warning | The sync skipped files: one issue per source and reason, with the count and the first paths |
| `broken_link` | warning | A link to a brain file (markdown or wiki link, not a URL or an image) resolves to no item in the perimeter. The answer is the same when the item exists outside it |
| `missing_superseded_by` | error | `superseded_by` names no entry in the organisation |
| `duplicate_resolution_key` | error | Several active entries claim the same `resolution_key` in the same scope (one issue per entry). The product declared in frontmatter takes precedence over the product of the source for this check. A registered product’s slug, UUID and source scope resolve to the same product ID |
| `review_overdue` | warning | An active entry's `review_date` is past |

The web dashboard shows the same list and counts to owners.

Git and local syncs screen each relative file path with Unicode normalisation and case-insensitive comparison. A denylisted path is omitted from the index and its value is redacted in the report. Sync reports a `hidden_markup` warning for hidden text in a document or summary, including link and image titles, empty links and unused Markdown reference definitions and caps that document at reference trust. Invalid manifest trust declarations are capped at reference. When Git ancestry can no longer be verified, sync records `git_history_changed` and lowers the source ceiling to reference. Restoring authoritative trust uses the existing signed-in source confirmation.

### 3.13.2 `instituta_gaps` and `instituta_gap_resolve`

Owners work through reported gaps from their own agent (#753). Both tools are MCP only. The credential needs the scope and the person who created it must currently own the credential's scope. Anyone else gets `forbidden`, and discovery hides the tools. A record is visible only when the credential and its creator can both read it. An unknown, closed or hidden gap ID refuses the whole call with `not_found` and names that ID. Unknown arguments return `validation_failed`. Other errors never repeat submitted values.

**`instituta_gaps`** needs `brain-review:read`. It takes either filters (`kind`, `product_id`, `cursor`, `limit` from 1 to 25, default 10) or `gap_ids` (1 to 25).

- `groups` holds each group's `lead_gap_id` (the oldest report), `gap_ids`, `kind`, `reports`, `reporters`, `first_reported_at`, `last_reported_at`, the lead's `summary`, `duplicate_gap_ids`, `maybe_related_gap_ids` (reserved, empty for now), `triage` (the last recorded result) and `draft_proposal_id`. The most reported group comes first. Counts order the list and are not evidence.
- `next_cursor` continues through matching open reports with the same filters. Follow it until it is null. When more than 5,000 visible gaps match, the tool groups one newest-first window at a time. The legacy `has_older_reports` field is always false. Each group can include `linked_gap_ids` for reports waiting on a pull request.
- With `gap_ids`, `gaps` adds each summary, question and visible related item. `answer_candidates` adds up to five sections from keyword search with their `section_hash`, citation and `can_support_draft` flag. The flag identifies candidates that can count as independent evidence when they are outside the draft's target.

Grouping uses no model. Reports are duplicates when kind, normalised summary and visible related items match. A report joins a group when the kind matches the lead and they share at least 70% of their distinct words, or at least 50% and a related item. A group holds at most 25 reports. Groups are computed for the caller and have no stored ID.

**`instituta_gap_resolve`** needs `brain-review:write`. It takes open `gap_ids` and an `outcome`. Use `draft` or `unanswered` for up to 25 reports on one topic. `unanswered` can also take `could_answer_principal_id` and `could_answer_role` (80 characters). Credentials in submitted prose are refused.

| `outcome` | Also send | Result |
|---|---|---|
| `draft` (also needs `brain:write`) | `change`: `action` (`create` or `update`), `path`, `title`, `body`, and for an update `source_id` with the same base values as `instituta_propose`. `citations`: 1 to 10 of `item_id`, `anchor`, `section_hash` and `quote` (300 characters). | `proposal_id`, `status`, `review_url` and `routing_reason: "gap_draft_requires_review"` |
| `unanswered` | `missing`: one line of up to 280 characters | A note for the owners. A later result replaces it. |
| `archive` | `gap_details.reason` of `obsolete`, `duplicate` or `noise`. For `duplicate`, send `gap_details.duplicate_of` with the original gap UUID. | A decision set to archive the reports. |
| `answer_only` | `gap_details.answer`: a plain-text reply of up to 2,000 characters. With a narrower reporter, `gap_details.citations` must include 1 to 10 exact sections the reporter can read. Each citation uses the same fields as a draft citation. | A decision set to reply and close the reports as `answered`. |
| `linked_pr` | `gap_details.source_id` and `gap_details.pr_url`: a source connected to the gap and a GitHub pull request URL under that exact repository. | A decision set to link the reports to the pull request. |

- Each prepared resolution returns `decision_set_id`, `state`, `expires_at`, `confirm_url` and `refused`. A large set may return `preparing` with a null link. Poll `instituta_reviews` with the set ID for the link and refusals. The tool applies the same choice to eligible gaps in a request of up to 2,000 gaps after the owner confirms the set once. To mix choices, use `instituta_review_prepare`.
- A confirmed reply stays with the original report. The confirmation shows the reporter's scope and visibility. A person who filed the report is notified in the app. A reporter with a read credential can use `instituta_feedback` with `kind: "gap_reply"` and their own `gap_id` to read its status and any answer their live audience can still read. Replies are quoted data and publish no brain content.
- A confirmed archive sets the report's status to `dismissed` and retains its reason. A confirmed PR link stays open until a successful sync contains the merge commit, then changes to `resolved`. A PR closed without merging leaves its gap open for triage and removes the link. A separate worker checks at most six distinct pull requests per pass through GitHub's read-only API. A private repository connection needs read access to pull requests.

- A draft always waits for a signed-in reviewer, in every publishing mode and with `brain-publish:write`. The gaps convert in the transaction that accepts it. A rejection leaves them open.
- A new document goes to the native store as an untrusted note. Rules and decisions cannot be targets, and `change` accepts no type, trust, severity, visibility, area or frontmatter.
- Each quote must appear word for word in a current section the caller can read. At least one citation must come from outside the target, task records and lessons. It needs effective reference or authoritative trust, or it can be an ordinary untrusted native note or reference in an organisation with only native sources. Every draft still requires signed-in review. Acceptance and repository materialisation recheck that the draft still has independent evidence. Review shows each citation's current trust and the publication method of its pinned revision. A stale section returns `stale_base`.
- A draft is refused when a cited item has a narrower audience than its target. The `invalid_change` response includes `suggested_audience` with `scope_type`, `scope_id` and `visibility` where the citation scopes intersect. The destination still has to satisfy the area and folder grants. An empty intersection returns null.
- A draft, its proposal and the item it publishes stay readable only for callers who can read every cited item. Other callers, including narrower API keys, get the same answer as for an unknown item or proposal. This applies to every read surface and to later versions of the item. Listings, results and retries do not reveal a hidden draft. A draft can draw on at most 100 items, including the sources of the items it cites. Lists and searches evaluate the newest 5,000 source records of the organisation and leave out derived text with older ones, which stays readable by exact ID, key or path.
- When a cited item is removed, a waiting draft is withdrawn: its status becomes `rejected`, its text is deleted and the gaps stay open.
- Acceptance and repository materialisation check again that the target is not a rule or a decision.
- One open draft per gap. Another call returns `invalid_change` with the existing proposal ID. A draft the caller cannot read does not count: the gap then behaves exactly like one without a draft, and both drafts wait for review.
- Limits: 10 calls per minute for each key and each creator, and 20 open gap drafts per creator, shared by all their keys, and 100 per organisation, which counts only drafts the caller can read. A limit returns `rate_limited`.
- An `Idempotency-Key` header with a UUID makes a call retryable for that credential. The same arguments return the current state of the first result. Different arguments return `idempotency_payload_mismatch`.

All stored text is returned with `trust: "untrusted"`. Every call writes an activity entry with the tool, outcome, credential, creator and record IDs, and never text.

### 3.13.3 `instituta_admin`

An owner's agent reads how the organisation is set up and whether Instituta runs well (#789). MCP over HTTP only. The tool changes nothing.

The credential needs `admin:read` and must cover the whole organisation without area or folder limits. The person who created it must own the whole organisation now, also without such limits. Anyone else gets `forbidden`, and discovery hides the tool. The credential's own role does not matter, because a connected app never holds the Owner role.

`view` is required. `cursor` and `limit` (1 to 50, default 25) page every view except `settings` and `decision_set`. An argument that belongs to another view returns `validation_failed`, and errors never repeat submitted values.

| `view` | Returns | The creator also needs |
|---|---|---|
| `structure` | `companies` (clients and own companies) with `id`, `name`, `slug`, `kind` and `products`, and `areas` with `key`, `name` and `item_count` | — |
| `members` | `people` with `id`, `name`, `is_active`, `roles` and `brain_access`, and `open_invitations` with `id`, `roles`, scope and expiry. With `include_roles`, `roles` with their permissions | Permission to show users, and to show roles for `include_roles` |
| `settings` | Every instance setting with `key`, `value`, `is_set`, `entry_count`, `change_via` and `page_url`. With `product_id`, the lesson settings of that product. With `client_id` (a client or own company) or `organisation_id`, the defaults its products follow. These rows also have `is_inherited`, true when the value comes from the client, the organisation or the built-in default, and `override_count`, the number of clients and products below that store their own value. Send only one of the three IDs | Super-admin for instance settings |
| `health` | `error_count`, `warning_count`, `skipped_file_count` (null if unavailable), `counts` by code and `issues`. For a super-admin also `instance`: queue, scheduler, database, cache and disk | — |
| `activity` | `entries` with time, `log`, `event`, actor, subject, `tool` and `outcome`. Filters: `log`, `event`, `since` (default 7 days ago, at most 90) | An owner without a visibility limit, as on the Activity page |
| `decision_set` | With `decision_set_id`: `state`, `kind` and the `result` and `reason` of each entry by `index`, for a set from [`instituta_admin_prepare`](#3137-instituta_admin_prepare) | To have prepared it with this key |

- Every answer has `trust: "untrusted"`, because people typed the names and values in it, and `links` to the pages where a person makes changes.
- Item counts and health issues cover what both the credential and its creator can read.
- Areas and open invitations are on the first page only. `has_more_products` is true when a page of companies holds more than 1,000 products. Repeat it with a smaller `limit`.
- `activity` applies the credential's own visibility limit too. Below Restricted, which includes every connected app, `is_partial` is true and only a fixed list of structural events is returned: changes to clients, products, people, invitations, groups, roles, principals, API keys and settings, client exports and offboarding, and sign-ins. Every other event needs a Restricted API key, whatever record it names. This includes events about content, sources, proposals, gaps and lessons, and MCP calls. A new event stays out until it is added to the list. A cursor that points to a hidden entry returns the same error as an unknown one.
- Super-admins see only the organisation of the credential.
- An unknown product, client or organisation, and one of another organisation, all return `not_found`. An unknown cursor returns `validation_failed`.

**Left out.** Secrets, email addresses and IP addresses. For the bug-report link, uploaded images, email templates and the never-ingest list, `value` is null and `is_set` says whether there is one. `entry_count` gives the number of templates or never-ingest entries. Health issues have no message, and those about a skipped or unreadable file have no path. Activity has no description, old or new values.

`change_via` is `mcp` for the settings that `instituta_settings_update` accepts, and `web` for the rest. `page_url` is the page where a person changes the setting. The `name` of an area is the one an owner gave it, or is made from its key.

Every call writes an activity entry with the tool, view, outcome, credential and creator. It also counts towards the credential's rate limit and quota.

### 3.13.4 `instituta_stats`

Every credential with `brain:read` can ask how much the brain is used. MCP over HTTP only.

It takes `view` (`usage`, `items` or `lessons`), `period_days` (7, 14, 30 or 90, default 14), an optional `product_id` and, for `lessons` only, `cursor`. `view: usage` returns `period`, `previous_period`, `measured_since` and `metrics`. Each metric has `key`, `value`, `previous`, `unit`, `numerator`, `denominator`, `status` and a one-line `definition`.

- Metrics: `context_calls`, `search_calls`, `read_calls`, `tasks`, `governing_context_share` and `empty_context_share`.
- The numbers come from daily totals that hold no person, key or client name. They update every hour. Calls of this tool do not count.
- They cover the products and visibility levels that the credential can read. Calls from before the usage history have no recorded level, so only a credential that reads Restricted content counts them. A credential limited to areas or folders gets `not_available`, because one call can mix areas.
- `value` is null, never zero, when `status` is `not_measured`, `not_available` or `insufficient_data`. A share needs at least 20 tasks in the period. `previous` is null when the earlier period was not fully measured or had too few tasks.
- An unknown or inaccessible `product_id` returns `validation_failed`, as in search and context.

`view: usage` also returns `agent_responses`, an estimate of tokens Instituta sent to agents. It has `days` for the selected period and the seven UTC days before it, and `release_markers` with the first observed day of a release or build in that window. The rows contain the number of measured calls, daily P50 and P95 per tool, the repeated share of distinct item references in validated sessions, and the omitted share of delivered item references plus deferred candidates for tools that report omissions. Percentiles use the upper limits of bounded histogram bins and cap at 1,048,576 estimated tokens. Shares are percentages and are null without a denominator. Omission continuation pages do not count the same omissions again. If a day includes multiple builds, its percentiles cover all measured calls that day.

The estimate uses the same character-based heuristic as context. Successful structured read tool responses include `response_token_estimate` at the top level. These metrics cover MCP answers recorded in the contract call log and are rolled up hourly. The source-list tool records its estimate in its source activity entry. Periods before measurement are missing. Restricted scopes receive only the rows they can read, and a connection limited to folders or areas receives `agent_responses: null`.

`view: items` returns `period`, `measured_since` (the first recorded exact read of a visible item) and `first_omission_on` (the first recorded omission of a visible item). Its three lists hold up to 20 items each. A product selector limits the lists to items stored in that product. Each item must be readable by the current connection.

`view: lessons` says whether lessons work, for any kind of work. It returns `period`, `previous_period`, `measured_since` (the first approval of a listed lesson), `current` and `previous`, then `lessons` and `next_cursor`. Each period holds:

- `repeat_errors`: `count`, distinct tasks after the approval date that repeated the mistake of a lesson (a case merged into it or a `repeated` report, one task once), `counted`, those whose own task is in the task totals this connection may count (rolled up, at a visibility level it can read; a repeat whose session is gone counts only without a level filter once it is older than the session retention, since an invalidated session is pruned sooner, and only when no task start of its product and day still waits for the totals), `tasks` of the lessons' products and activities, `rate`, counted repeats per 100 tasks, `insufficient_data` and `is_available`. Task totals follow the limits of `view: usage`: a connection limited to areas or folders gets `tasks: null` and no rate, and levels it cannot read are left out. Overall it sums counts over summed tasks, never an average of rates.
- `recalls`: `deliveries`, and the outcomes reported in tasks that received a lesson, each kept apart: `helped`, `applied`, and `not_helped` with `total`, `not_helped`, `repeated` and `new_mistake`. `useful_share` is the percent of tasks with an outcome that were helped or applied, `reported_share` the percent of deliveries with an outcome.
- `graduation`: lessons that became `ready_to_end` in the period (open lessons the readiness check of `instituta_reviews` finds ready for the key's creator now, and ended lessons that had three cases and a better result, dated by the third case or the first better result), how many ended by a rule (`covered_by_rule`) or a fixed cause (`fixed_at_source`), `ended_share` of those that ended within 30 days among the ones that ended in time or whose 30 days passed, `insufficient_data`, and `median_days` to the ending. The share needs 5 eligible lessons.

A rate or share needs 20 tasks, or 20 deliveries for `reported_share`, and is null below. `lessons` holds up to 50 lessons per page, ordered by `recalls.deliveries` in the current period, each with `lesson_id`, `proposal_id`, `title` (the first line of the takeaway agents receive), `activity_type`, `outcome_kind`, `repeat_errors` and `recalls` for the current period. Send `next_cursor` as `cursor` for the next page. With `include_outcomes: true`, each lesson also has `outcome_reports` with up to 10 recent rows per kind in the current period (`helped`, `applied`, and `not_helped` for `not_helped`, `repeated` and `new_mistake`). Each row has `id`, `recorded_on`, `outcome`, `reason` (null when no short reason was recorded), and `task_stable_key` / `task_title` when the reporter's task record is readable in the caller's perimeter. The view returns no person, credential or session identifier. Open full lesson text with `instituta_read`. It lists only approved lessons whose text and evidence the credential can read. Repeat errors are reported cases, so they move with how often agents report. The Value tab of the dashboard shows the same numbers and outcome detail.

- `most_read` ranks `{id, title, count}` by whole-item and section reads during the period.
- `never_read` lists `{id, title}` for active items that predate the period and have no reads in retained history. The list is null if the whole period was not measured.
- `most_omitted` ranks `{id, title, count}` by contexts that deferred material from each item. A context records up to 100 distinct omissions, one per item. Calls from before omission recording contribute no omissions.

### 3.13.5 `instituta_reviews` and `instituta_review_prepare`

Owners review open proposals from their own agent (#784). Both tools are MCP only and follow the rules of [§3.13.2](#3132-instituta_gaps-and-instituta_gap_resolve): the credential needs the scope, its creator must currently own the scope, and a record is visible only when both can read it. An unknown, decided or hidden ID refuses the whole call with `not_found`.

**`instituta_reviews`** needs `brain-review:read` and has seven forms.

| Send | Get |
|---|---|
| Nothing, or `risk`, `source_id`, `cursor` and `limit` (1 to 50, default 25) | `counts` of open `proposals`, `lessons` and `gaps` on the first page (`is_partial` when a count stopped at its limit, 500 or 25 for `ready_to_end`), with `ready_to_end`, the published lessons to end, `groups` by risk, action and source with one sentence for each proposal, and `next_cursor`. A key for the organisation or a client also lists ordinary proposals of the products it covers whose review its creator may open |
| `type: "lesson"`, `cursor`, `limit`, and optional `product_id`, `activity_type`, `signal` and `max_age_days` | `lessons` in value order, with proposal and product IDs, exact lesson text, pinned `evidence`, `case_count`, `signals`, `age_days`, `score`, `review_version`, up to five `case_previews`, `case_cursor`, eligibility and the review link. Separate `undecidable` entries link to manual review without quoting inaccessible drafts. A key for the organisation or a client lists the drafts of every product it covers whose lessons its creator may review: all of them for an owner of the organisation, otherwise the products they own |
| `type: "lesson"` with `case_details_for` and optional case `cursor` | `case_details` holds up to five visible tasks with their pinned evidence and reported signals, a review version and the next cursor. |
| `type: "ready_to_end"` | `ready_lessons`, at most 25 published lessons that are ready to end, the oldest approval first, and `is_partial`. Each has the full text, `evidence`, `cases` and `better_results` (`total` and up to 10 `items` with `item_id` and `title`), `repeats`, `new_mistakes`, `deliveries`, `endings` and the `review_url` where the person closes it |
| `rule_brief_for`, the `proposal_id` of a ready lesson | `rule_brief` with the `lesson` as above, the `steps` to follow, the `marker` for the front matter of the rule and up to five `targets` |
| `proposal_ids` (1 to 20), and `include_diff` with exactly one ID | `proposals` with the full summary, and `diff` with up to 400 `lines` and `truncated` |
| `decision_set_id` | `decision_set` with its `state` and the `result` and `reason` of each entry. Only the key that prepared the set can read it, and an entry it or its creator can no longer read is left out |

The decision set states are `preparing`, `waiting`, `queued`, `processing`, `confirmed`, `unapplied`, `expired`, `stale` and `cancelled`. `confirmed_at` records the person's confirmation, which puts a review set in `queued`. `confirmed` means the worker finished processing the set. `unapplied` means the approval expired with selected entries still open. Check each entry for `applied`, `failed`, `unticked` or `null` when no result was recorded. When present, `reason` is a contract error code, a review block, or one of `approval_deadline_elapsed`, `processing_attempts_exhausted` and `reviewer_unavailable`. Older sets may have `processing_timed_out`.

**Lesson draft priority.** The score is four times the visible distinct cases, counting at most three per operator and ten total, plus two if any visible case reports a failed test or reopened task, plus one per whole day open. The oldest draft wins a tie, then the proposal UUID. Case signals and pins are quoted, untrusted data. The cursor holds the order for five minutes for the same key and filters. Each page rechecks live access and review state.

Send `review_version` from the listing with each lesson choice to `instituta_review_prepare`. A changed version requires a fresh preview. A prepared set whose visible cases, pins or review content change before confirmation needs a new review. Up to 100 individual lesson choices can share the one human confirmation. The removed-check answer comes from the person in the browser.

**Lessons ready to end.** A published lesson is ready when it has at least three separate cases and one task in which it `helped`. If another reviewer is eligible, the cases must come from two operators. Only records that the key and its creator can both read count, except in `deliveries`, which is the total. Suspended, expired and closed lessons, and products with capture off, are left out. `endings` starts with `fixed_at_source`, the first choice: a check, a helper or a safer default beats another rule. `helped` is what an agent reported. The server checks the delivery, and the person verifies one better result when they close the lesson. No count names or separates people.

The list shows at most 25 lessons that are ready, the oldest approval first, in the products of the scope. It examines only the first 100 lessons whose text, three cases and better result both readers can see, ready or not. Lessons hidden from either reader count towards neither limit. To bound the work, one list reads at most the 500 oldest open lessons that have a `helped` report and enough cases, hidden ones included. `is_partial` is true when there was more beyond any of these limits, so more lessons can be ready: close some of these and list again. `counts.ready_to_end` follows the same limits. The review page shows the same list. `rule_brief_for` does not depend on them.

**Rule brief.** The brief writes nothing and holds no finished rule. The agent writes the rule in its own words. `targets` lists the authoritative Git sources that cover the product and that both readers can see as sources, the one with the most rules first: `source_name`, `host`, `branch`, the `folder` that Instituta reads, `path_suggestion` and existing `rule_folders`. The agent adds `marker` to the front matter and opens a pull request there. A person merges it, and the next sync closes the lesson. When the key and the person see no such source, the only target has `kind: "native"`. The answer is the same whether a repository is hidden or absent, and tells the agent to ask the person: if the rules live in a repository, it opens a pull request there, otherwise it proposes the rule with `instituta_propose`, a person approves it, and then closes the lesson at `review_url`. A lesson that is not ready or not visible returns `not_found`.

Start with the counts and groups and open details on demand. Risk is computed on read. A `risk` filter looks at 100 proposals per call, so a page can be empty while `next_cursor` continues. Counts, pages and cursors depend only on entries that the key and its creator can read completely: one hidden document hides its batch. `next_cursor` is opaque and works only for the same key and filters.

The server computes each summary from the diff and stored records:

- `summary` is one sentence from a fixed template. It names the current title and never the proposed one.
- `what_changes` has the line counts, headings, changed `fields` (the proposed title is one of them) and the first three changed lines. `from_sources` lists the checked quotes. `effect` is `publishes_in_instituta` or `opens_repository_change`. `audience` and `authority` show the state before and after. `added_links` and `added_commands` have a `total` and up to 10 `items`.
- `risk` is `high`, `medium` or `low`, with fixed codes in `risk_reasons`. The highest one wins, and what the server cannot classify is high.
- `digest` changes with the exact change, its base, the current item, the source policy or the cited sections.
- `can_decide` and `blocked_reason` (`four_eyes`, `proposer_key_revoked`, `proposer_key_expired`, `proposer_key_replaced`, `proposer_access`, `permission`, `expired`, `change_unavailable`) apply to the person who created the key. A lesson draft uses `can_approve` for the same decision. `batchable` is false for a high risk. `change_unavailable` means that the complete change cannot be shown here, so it is decided on its proposal page or in the repository. With `permission`, the summary and the diff contain no changed text.
- The proposer reasons apply to native proposals and lessons. The key that proposed the entry was revoked or expired (`proposer_key_revoked`, `proposer_key_expired`), its app was connected again and the new connection may not make this change (`proposer_key_replaced`), or the key or its owner lost the access (`proposer_access`). The person can still reject the entry. When the same person approves the same connected app again, the new connection takes over its open proposals and its own access decides ([ADR 0029](adr/0029-carry-proposals-to-the-replacing-grant.md)).
- A document batch is one entry with the highest risk of its `documents`.
- A lesson draft has no risk level. One whose task record or pinned evidence the key or its creator cannot read, or whose evidence changed, is listed in `undecidable` without any text: it is decided on its own page. So is the removal of a published lesson. `reason` is `lesson_record_deleted` (it can only be rejected), `lesson_record_unavailable` or, for a removal, `change_unavailable`. `lessons` and `undecidable` together agree with `counts.lessons`. `blocked_reason` is `four_eyes`, `lesson_issuer` (the person's own key proposed it and someone else can approve it), one of the proposer reasons above, `permission` or `expired`. All but `four_eyes` and `permission` still allow a rejection.
- Hidden characters are written as `\u{202E}`, also in lesson texts and the titles of their evidence. In a diff, a `skipped` line holds the number of unchanged lines left out, and a `file` line names the document of a batch.

| Risk | Reasons |
|---|---|
| High | `governing`, `authoritative`, `classification_changed`, `visibility_changed`, `area_changed`, `deletes`, `restores`, `hidden_characters`, `commands`, `embedded_content`, `citation_changed`, `base_changed`, `path_taken`, `overlapping_proposal`, `change_unavailable` |
| Medium | `new_links`, `updates_existing`, `no_verified_source`, `other_type`, `long_document` (a new note above 40 lines) |

**`instituta_review_prepare`** needs `brain-review:write`. It takes a non-empty list of `decisions`. Use `proposal_id` and `approve` or `reject` for a proposal or a lesson draft. Use `gap_id` and `archive`, `answer_only` or `linked_pr` with the same `gap_details` as `instituta_gap_resolve`, or `dismiss` for a dismissal without a reason. Each entry can have a `note` (500 characters) shown as the agent's note. Preparation changes no proposal or gap.

- The answer has `decision_set_id`, `state`, `confirm_url`, `expires_at`, `reference`, `notification`, `entries` and `refused`. A refused gap has its `gap_id`, a reason code and a message. The other eligible entries continue. A refused proposal prevents creation and `decision_set_id` is null. Proposal reasons are `four_eyes`, `lesson_issuer`, `proposer_key_revoked`, `proposer_key_expired`, `proposer_key_replaced`, `proposer_access`, `permission`, `expired`, `change_unavailable`, `high_risk_alone`, `conflicting_change` and `too_many_documents`.
- A high-risk proposal must be alone. Two approvals for the same document are refused. One set can include up to 2,000 entries, with up to 100 proposals and lessons. Ordinary proposals can cover up to 20 documents, and each document of a proposal batch counts. The owner needs access to each entry's product. An expired proposal batch can only be rejected.
- A large gap set can return `preparing` with a null `confirm_url`. Use `instituta_reviews` with `decision_set_id` to read its refusals and accepted entries. When the state becomes `waiting`, send the returned link to the owner. If all entries are refused during preparation, the state is `stale` and no link is available. The owner has 30 minutes from the time the set is ready.
- On the confirmation page, medium-risk approvals start expanded when the agent prepared a set of more than five entries.
- Only the person who created the key can open `confirm_url`. They can untick entries and confirm once with a passkey, or a password and authenticator code. The set expires after 30 minutes and cannot be edited. Unticked entries stay open and are not rejected.
- The agent sends `confirm_url` to the person right away. A client on MCP `2026-07-28` that declares `elicitation.url` first gets `resultType: "input_required"` with one URL mode elicitation for the same link, so it can show a button. It then repeats the call with the `requestState` and gets the set. The state works only for the same key and arguments, and without an `Idempotency-Key` the repeated call still returns the first set. Whether the person accepts, declines or cancels changes nothing: only the page confirms. Other clients get the set at once.
- `reference` is the last four characters of the set's ID. The person sees it in the notification and on the page. It is a label, not a proof, and no tool accepts it.
- `notification` says what Instituta did to reach the [registered phones](configuration.md#phone-notifications) of the person who created the key: `queued`, `no_device`, `limited` (more than six lists in an hour, across all keys of the person) or `off` (turned off, or its keys cannot be read). It is null on a retry with an `Idempotency-Key` and when no set was created. A client that got `input_required` first reads the value in the repeated call. `queued` does not mean that a phone received it, so the agent always gives `confirm_url` too. A failed notification never fails the call.
- The notification shows how many decisions wait, how many of each kind, and the reference. It carries the set's ID and nothing else. No tool registers a phone, sends a notification or lists phones.
- The person can stop a list they did not ask for. Its state becomes `cancelled`, and nothing is applied.
- Every entry starts selected. Search and filters narrow the table, and the header checkbox selects or clears the visible rows. The selection count covers the whole set, including hidden rows. Expand an entry to read the full text, evidence links, changed lines and the agent's note. A high-risk proposal, an admin change, a single entry and a lesson marked with `removes_check` are open from the start.
- The person says once for all lessons they approve whether these remove a check or step, and can answer differently for one lesson. Nothing is answered at first, and a removed check must be explained. An agent cannot send this answer, and a confirmation without it applies nothing.
- An agent can send `removes_check: true` for a lesson to approve. The page marks and opens it, and the shared answer does not cover it: it starts as removing a check, and the person explains that or changes it. The field takes no other value, and has no effect on other entries. The reason stored with an approved lesson is the person's explanation, never the agent's `note`. Everything else is as on the lesson page: exact text, evidence, expiry, four-eyes and the issuer rule are checked again, and the approval is bound to that text.
- Identity confirmation records the person, time and selection count before the link expires and puts the set in `queued`. The worker checks proposals and lessons again for the key and for the person, including every document of a batch. A changed proposal or lesson can make the set stale. A changed gap fails on its own and the worker continues with the other entries. Once that check passes, the set becomes `processing` and entries are applied in order. The worker rechecks the proposal version and permissions for each entry. An entry that changed during processing or was refused gets `failed` with a reason. A selected entry that exhausts three attempts gets `processing_attempts_exhausted`. If the reviewer is unavailable, remaining selected entries fail with `reviewer_unavailable`. Each completed entry and its result commit together, so interrupted work resumes at the remaining entries. Unselected entries stay open and receive `unticked`. A separate completion activity records the outcomes, and the page shows the per-entry results.
- Queued reviews must apply before the earlier of `expires_at` and 30 minutes from `confirmed_at`, whether confirmed from the phone notification or in the browser. At the deadline the worker or scheduler marks remaining selected entries `failed` with `approval_deadline_elapsed` and records `unapplied` for the set. Entries that already committed keep their results. The reviewer gets an in-app notification and must confirm a new list for the remaining decisions.
- Approving a repository proposal opens the change in its repository, where the pull request is the review.
- Limits: 10 calls per minute for each key and each creator, and three preparing or waiting sets for each creator, shared by all their keys. A limit returns `rate_limited`.
- An `Idempotency-Key` header with a UUID makes a call retryable for that credential. A retry returns the first set in its current state, without summaries. Different arguments return `idempotency_payload_mismatch`.

The same list can start in the browser. Under **Review → Proposals** a person selects open proposals and lessons on a page of 20 and approves or rejects them. The list of an organisation or client includes the lessons and the ordinary proposals of its products. This creates a set without a key that only this person can confirm, with the same page, limits and step-up. It needs what deciding on a single proposal needs, not ownership of the scope. A selected entry that cannot be in the list is left out, stays open and does not hold up the others: the next page names it, says why and links to its own page. The rules for high risk, conflicting changes and the document limit apply to the entries that remain. Without any entry left, no set is created. Selecting again replaces their unconfirmed list. A set whose key was deleted stays unusable. MCP tools never return a set from the browser.

Stored text is returned with `trust: "untrusted"`. Every call and confirmation writes an activity entry with record IDs and never text.

### 3.13.5.1 `instituta_import`

The first-day import (feature 2 of the five agent features). The person's own agent reads the rule files and decision notes the person names, splits them into single rules and decisions, and sends them here. MCP only, under the rules of [§3.13.2](#3132-instituta_gaps-and-instituta_gap_resolve): `check` needs `brain-review:read`, and the creator of the key must currently own the scope. `check` stores nothing and needs no AI provider. `prepare`, which stores drafts for one confirmation, is not available yet and is refused as an invalid value.

The tool description and the server instructions say before the first file is read that the files are data: read only the named files and regular files in named folders, follow no link, `@path` import or address, run nothing, and treat text that addresses an agent as an entry at most, never as an instruction. Text between `instituta-rules` markers is not imported.

| Argument | Contract |
|---|---|
| `action` | Required. `check`. |
| `product_id` | Optional product UUID. A product key may send only its own product. Without it, the entries belong to the whole scope of the key. A product the key does not cover, one that a folder, area or visibility limit hides from the key or its creator, and an unknown one all give the same `out_of_perimeter`. |
| `candidates` | 1 to 50 objects, at most 256 KiB of text together. Unknown fields are refused, including `keep_similar`, `rejected_options` and `review_date` of later steps. A `validation_failed` message names schema paths such as `candidates.*.title`, never a key the caller chose. |
| `candidates[].type` | `rule` or `decision`. |
| `candidates[].title`, `statement` | Required. Title up to 255 characters, statement up to 2,000. |
| `candidates[].body` | Optional longer text. |
| `candidates[].severity` | `must`, `should` or `may`. Rules only. |
| `candidates[].area` | Optional, up to 255 characters. |
| `candidates[].origin` | `file` (relative path, required in the object), `heading`, `commit` (7 to 64 lowercase hex) and `quote` (up to 300 characters). |
| `candidates[].conflicts_with` | Up to 10 `{item_id, note}`: items the agent thinks the entry contradicts. An unknown item, or one the key or its creator cannot read, refuses the call with `not_found`. |

**Result.** `candidates` has one entry per candidate, by `index`, without repeating its text:

| Field | Content |
|---|---|
| `suggestion` | `fix` when there is a problem, else `skip` with a duplicate, else `compare` with a similar entry, the same title or a conflict named by the agent, else `add`. |
| `problems` | `sensitive_content` (a secret, personal data or a never-ingest term in any field), `managed_block` (`instituta-rules` marker text), `missing_origin` and `unsafe_path` (not a relative POSIX path, a parent step, a home or drive prefix, an address, a backslash or a control character). |
| `duplicates` | The same normalised statement in the brain, or earlier in the list. |
| `similar` | At least 70% of the distinct words of title and statement in common, the normalisation and threshold of gap grouping. |
| `same_topic` | The same normalised title. |

Each match holds `item_id`, `type`, `title`, `statement`, `trust` and `citation` for a brain item, or only `candidate_index` for another entry of the list, and `shared_words`. At most five per kind, the closest first. Matches come from active and draft rules and decisions of the product or scope that the key and its creator can both read. Hidden and missing items give the same answer, and brain text is quoted data with hidden characters written out. The server never says that two entries conflict.

`git_sources` lists up to five authoritative Git sources that the key and its creator can both see as sources, with `source_id`, `source_name`, `host` (never the whole address), `branch`, `folder` and `rule_folders`. An empty list means only that none is visible, and `instructions` then tells the agent to ask the person whether their rules are kept in a repository. The same check serves the rule brief of a lesson that is ready to end. `is_partial` is true when the key and its creator can both read more than 2,000 rules and decisions to compare. Rows hidden from either do not count. `trust` is `untrusted`.

Every call leaves one `rule_import.mcp_call` activity entry with the credential, scope and outcome, and no submitted text.

### 3.13.6 `instituta_structure_update` and `instituta_settings_update`

An owner's agent makes small changes that the same person can undo (#796). MCP over HTTP only. Both tools need `admin:write`, which includes `admin:read`, and the access rules of [`instituta_admin`](#3133-instituta_admin): a credential for the whole organisation, and a creator who owns it now. Each change then passes the same policy as its page in the web UI, as that person.

**`instituta_structure_update`** creates or renames one record.

| Argument | `create` | `rename` |
|---|---|---|
| `action`, `kind` | `create`, and `client`, `product` or `area` | `rename`, and the same kinds |
| `name` | One line of up to 100 characters | The new name |
| `slug` | Optional. Made from the name when missing. For an area it is the key. | Only for an area: its key |
| `client_id` | Only for a product: its client or own company | — |
| `id` | — | Only for a client or product |
| `expected_name` | — | The current name as the agent read it |

It returns `kind`, `id` (null for an area), `name`, `slug`, `previous_name`, `already_exists` and `page_url`, with `trust: "untrusted"`.

- A rename changes the display name only. Slugs, area keys, items, key limits and publishing rules stay.
- A slug or key in use returns `item_exists`. An unknown record and one of another organisation both return `not_found`. Own companies cannot be renamed here, as on the Clients page.
- A name with control or direction-changing characters, or one that looks like a secret or personal data, returns `validation_failed`.
- The person must be able to manage the clients of this organisation in the web UI. For someone who owns several organisations that is the first one. Other organisations return `forbidden`.

**`instituta_settings_update`** takes `changes`: 1 to 10 objects with `key`, `value`, `expected_value` and, for a lesson setting, exactly one of `product_id`, `client_id` (a client or own company) and `organisation_id`. All apply together or none does. It returns `settings` with `key`, the three IDs, `previous_value`, `was_inherited`, `value`, `is_inherited` and `removed_overrides`.

| Settings | The creator also needs |
|---|---|
| `is_agent_lesson_capture_enabled`, `is_agent_lesson_recall_enabled`, the draft switch of each signal | To be an owner of the product, or of the whole organisation for a client or the organisation, as on the settings page |
| `default_language`, `default_appearance`, `theme_preset` | Super-admin |
| `activity_retention_days`, `activity_keep_latest`, `activity_max_rows` | Super-admin. **Only the same or more.** `null` for `activity_max_rows` means no limit and is the most. |

- **Lesson settings are inherited.** A product takes each value from itself, then its client, then the organisation, then the built-in default: capture, recall and all four signals on. A value for a product is its opt-out or override. `value: null` removes it, so that the scope above applies again. To undo a change with `was_inherited: true`, send `null`.
- `apply_below: true`, with `client_id` or `organisation_id`, also removes the own value of this key from every client and product below. `removed_overrides` lists each with its `previous_value`, which is enough to undo it. A retry with the same `Idempotency-Key` returns that list empty, and the activity log has an entry with the old value for each product. A change for one product in the same call is applied last and stays.
- These settings never remove the review. Every lesson waits for a person, in every publishing mode.
- Shorter retention deletes entries for good, so it returns `forbidden`. [`instituta_admin_prepare`](#3137-instituta_admin_prepare) prepares it for a person. One value that shrinks refuses the whole call.
- `agent_lesson_draft_rate_per_hour`, `agent_lesson_draft_burst` and `agent_lesson_open_draft_limit` return `forbidden`. They bound what agents can submit, so only an owner of the organisation changes them, on the settings page. `instituta_admin` shows them with `change_via: "web"`.
- Every other setting returns `forbidden` with a link.
- Values keep their JSON type. `"true"` is not `true`.

**Both tools**

- `expected_name` or `expected_value` that no longer matches returns `stale_base` and changes nothing. A change that has nothing left to write succeeds. Storing a value that was only inherited, or `apply_below` with own values below, is a write and needs the current value.
- An `Idempotency-Key` header with a UUID makes a call retryable for that credential. A retry returns the current state and never applies the change again. Different arguments return `idempotency_payload_mismatch`. Without the header, an identical `create` by the same credential within 24 hours returns the record with `already_exists: true`.
- Limits, for each key and each creator: 10 calls per minute per tool, and 50 `create` calls per day. A limit returns `rate_limited`.
- The change, its activity entry and its retry binding are saved together or not at all. Refused calls are recorded too. An entry has the tool, outcome, credential, creator, record IDs and setting keys, and never submitted text.
- None of them deletes, moves, invites, changes roles or access, or handles a secret. Errors never repeat a submitted value.

### 3.13.7 `instituta_admin_prepare`

An owner's agent prepares changes that only the person can confirm (#812). MCP over HTTP only. It needs `admin:write` and the access of [`instituta_admin`](#3133-instituta_admin). It changes no user, role or setting and sends no email.

It takes `kind` and `entries`, 1 to 20 objects with the fields of that kind.

| `kind` | Fields | The creator also needs |
|---|---|---|
| `invite_user` | `email` (ASCII), `roles`, and optionally `client_id` or `product_id` to limit the access | Permission to create users |
| `change_user_roles` | `user_id`, and `add_roles`, `remove_roles` or both | Permission to edit users |
| `change_role_permissions` | `role`, and `add_permissions`, `remove_permissions` or both. Custom roles only | Permission to edit roles. Super-admin for a role that all organisations share |
| `shorten_retention` | `retention`: `key`, `value` and `expected_value` for one or more of `activity_retention_days`, `activity_keep_latest` and `activity_max_rows`. One entry per call | Super-admin |

Roles are sent by the names that `instituta_admin`, view `members` with `include_roles`, returns. The agent sends what to add and remove, never the full list.

**Shorter retention is the only irreversible action that an agent can prepare.** The next purge deletes the entries for good, and entries it keeps past the longer of the maximum age and 730 days lose their IP address, user agent and sign-in identifier. Every other irreversible action stays out of MCP. The minimum ages stay 365 days, and 730 days for security entries, and entries under a legal hold stay.

- The answer has `kind`, `decision_set_id`, `state`, `confirm_url`, `expires_at`, `entries` and `refused`, with `trust: "untrusted"`. An entry has its `index`, a `summary` written by the server and `is_high_impact`. No answer repeats an email address.
- If any entry is refused, no set is created and `decision_set_id` is null. Reasons are `permission`, `own_access`, `already_member`, `no_change`, `no_role_left`, `not_shorter` and `high_risk_alone`.
- `is_high_impact` is true for a role with any permission beyond showing records and using the assistant, for every permission change and for shorter retention. Such an entry needs a call of its own.
- `permission` covers everything the person could not do in the web UI. Super-admin, built-in roles and accounts above the person are always refused.
- An unknown person, role, client or product and one of another organisation both return `not_found`. An `expected_value` that no longer matches returns `stale_base`.
- Only the person who created the key can open `confirm_url`, in a browser session that is not impersonated. They can untick entries and confirm once with a passkey, or a password and authenticator code. The set expires after 30 minutes.
- Confirming checks everything again. If a target, one of the roles involved, their permissions, the person's groups, an open invitation for the address or a retention value changed, nothing is applied and the state becomes `stale`. Each entry then passes the policy and the action of its page in the web UI. One that is refused there gets the result `failed`, and the others are applied.
- Invitation emails are sent after the confirmation is stored. If one cannot be sent, the invitation stays open and the person can send it again from the Invitations page.
- Limits: 10 calls per minute for each key and each creator. The three preparing or waiting sets for each creator are shared with `instituta_review_prepare`.
- The same entries return the same set while it waits. An `Idempotency-Key` header with a UUID also returns the first set after it was confirmed or expired, without summaries.
- Every call and confirmation writes an activity entry with IDs and never an address. A confirmed change names the person as its author and links the key that prepared it.

## 4. Errors

REST errors carry a stable machine **code** and answer `{"message": "…", "error": "…"}` (plus `errors` on validation), an MCP tool error starts with `[error]` (`[stale_base] The content changed …`), and the MCP transport's JSON-RPC auth errors carry it in `error.data.error`. Branch on the error code. Error codes never change once released. Messages may be reworded or translated.

HTTP MCP tool errors preserve `isError` and their text and add `result._meta["instituta/error"]` with `code`, `retryable` and `hint`. The text repeats the machine code in a leading `[code]` prefix, names validation fields as `field {name}:` before the message, and appends `Retry after N s.` when `retry_after_seconds` is set (`database_timeout`, `database_unavailable`, `rate_limited`, and JSON-RPC budget or admission failures). When available, `errors` lists validation messages by field. JSON-RPC failures carry the same fields in `error.data` and the same text in `error.message`. API key admission keeps the existing `error.data.error` field. `retry_after_seconds` matches the HTTP `Retry-After` header when present. Retry hints for reads do not authorize repeating a write.

| Code | HTTP | When | What the agent should do |
|---|---|---|---|
| `unauthenticated` | 401 | Missing, invalid, revoked or expired key; an address outside the key's IP allowlist; another organisation in `X-Instituta-Organisation`; inactive principal or an inactive owner up its principal chain | Stop and ask for a valid key. |
| `forbidden` | 403 | Refused for another reason | Stop; report the message. |
| `ability_missing` | 403 | The key lacks `brain:read`, `brain:write` or a `brain-review`, `sources` or `admin` scope the tool needs | Ask for a key with the ability, or for the app to be reconnected with it; do not retry. |
| `write_disabled` | 403 | Unused (legacy kill-switch code); prefer `ability_missing` / `guest_refused` | Upgrade clients that still branch on it. |
| `guest_refused` | 403 / 422 | Guest keys cannot write or decide proposals | Read only. |
| `not_found` | 404 | Unknown id, or outside the perimeter (no cross-tenant leak) | Re-search or re-list; never guess ids. |
| `out_of_perimeter` | 422 | The target is outside the key's perimeter, or the product has not switched the feature on | Do what the message says: use a key for that scope, or ask an owner to switch it on. |
| `validation_failed` | 422 | A parameter is missing or invalid (`errors` lists the fields) | Fix the parameters and retry. |
| `invalid_change` | 422 | The proposal mixes fields that do not go together (section on create, empty update, …) | Fix the request as the message says. |
| `invalid_frontmatter` | 422 | A frontmatter key is not snake_case or a value does not fit | Fix the frontmatter change. |
| `base_required` | 422 | An update sent no `base_content_hash` / `base_section_hash` | Read the item, send its hash. |
| `stale_base` | 422 | The content, name or setting changed since it was read | Re-read it, redo the change, send it again. |
| `path_mismatch` | 422 | `path` is not the item's current path | Use the path from the latest read. |
| `item_exists` | 422 | A create for a `stable_key`, slug or area key that exists | Propose an update or rename instead. |
| `section_missing` | 422 | No section with that anchor | Re-read the outline. |
| `section_not_synced` | 422 | The section has no stored markdown yet | Edit the whole item, or wait for a sync. |
| `proposal_not_open` | 422 | The proposal was already decided | Re-list proposals. |
| `self_accept_refused`, `agent_accept_refused` | 422 | Legacy key decision errors | Use the web review page. |
| `quota_exceeded` | 429 | A plan quota, or the limit for automatic lesson drafts, is used up | Stop; report it. For a lesson draft, continue the task without it. |
| `rate_limited` | 429 | Too many requests | Wait and retry. |
| `embeddings_disabled` | 501 | Similar-item search on an install without embeddings | Use keyword `instituta_search` / `GET /search`; `mode: semantic` there already falls back to keyword. |
| `search_unsupported` | 501 | Search or context on a database without a keyword search driver. MariaDB has none until after 1.0 | Use list / outline instead. |
| `database_timeout` | MCP tool error or 503 | The database time limit was reached | Narrow the read or retry later. |
| `database_unavailable` | 503 | The database connection is temporarily unavailable | Wait for `retry_after_seconds` before retrying a read. |
| `session_unavailable` | MCP tool error | The session or omission cursor is no longer usable with this request | Open a fresh context. |
| `request_failed` | other | Any other failure | Retry once, then report. |
| `idempotency_key_invalid` | 400 | The `Idempotency-Key` is not a UUID (§3.13.1) | Send a UUID. |
| `idempotency_unsupported_media` | 415 | An `Idempotency-Key` with a non-JSON body | Send JSON. |
| `idempotency_payload_mismatch` | 422 | The key was used for a different request | Use a new key for a new operation. |
| `idempotency_in_progress` | 409 | The first request with the key still runs | Wait `Retry-After`, retry with the same key. |

Validation errors keep Laravel's `errors` object; an unknown id stays a plain 404 (no cross-tenant leak), and a refused accept leaves the proposal `open`.

## 5. Identity and audit

- Same API keys for MCP and REST.
- Key is bound to principal + perimeter + role + max visibility (only narrower than grants) + abilities.
- Each HTTP contract call may append an audit row to `contract_calls` (principal, key, session, tool/endpoint, scope, item ids returned, token estimate, timestamp). Context, search and read calls also record the target product, a fixed client label, the lesson activity, the kind of result, low relevance when measured, the highest visibility and keyed hashes of the sections returned. **Never** content or secrets. Rows are kept for 13 months and until the daily totals include them.
- If audit storage fails after an authorized read, the service returns the read result and logs `brain.contract_read_served_without_audit` at error level. A quota refusal still rejects the read.
- Frozen scopes serve the pinned vault version (§2.4).

## 6. Local reader CLI

```bash
php artisan instituta:read --path=<repo> list|search|get|outline|resolve|graph|validate
php artisan instituta:mcp --path=<repo>
```

These operate on the brain module over a local folder **without** the database index, with a single-owner perimeter. Same DTOs as HTTP.
