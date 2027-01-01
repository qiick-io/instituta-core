# Configuration

Environment lives in `.env` (never commit secrets). Defaults favour SQLite + database queue/cache/session (`--stack=minimal`).

## Application

| Variable | Purpose |
| -------- | ------- |
| `APP_NAME` | Display name |
| `APP_URL` | Public URL (Herd, reverse proxy, or Compose port) |
| `APP_KEY` | Encryption key (`php artisan key:generate` if empty) |
| `APP_ENV` / `APP_DEBUG` | `local` / `true` in dev; `production` / `false` in prod |

### Built-in web roles

| Role | Access |
| ---- | ------ |
| `super-admin` | Administers the instance, including its name, branding, localisation defaults, authentication and security settings, and permission synchronisation. |
| `admin` | Administers users, groups and custom roles within the current organisation through the laravel-access perimeter. Can consult the permission catalogue and see its organisation's and shared role definitions. |
| `reader` | Uses personal settings and reads brain content allowed by their brain grants. Administrative inventories for users, groups, roles and permissions require an additional role with the relevant permission. |

Web roles govern administration. Brain grants independently govern access to organisation, company and product content, including owner-only actions. The instance settings policy requires a super-admin web session for both pages and direct submissions. The public REST API exposes brain operations.

To grant **super-admin** to an existing user, first remove and save their organisation roles across all organisations, including roles inherited from groups. Then edit the user again and select **super-admin** alone. The edit form flags existing role conflicts under **Roles** and new role-granting group selections under **Groups**. Invitations can include **super-admin** only on its own.

## Database and stack

| Variable | Notes |
| -------- | ----- |
| `DB_CONNECTION` | `sqlite` (default), `pgsql`, or `mysql` |
| `QUEUE_CONNECTION` | `database` (minimal) or `redis` |
| `CACHE_STORE` | `database` or `redis`, shared by every web, worker and scheduler process. The [activity purge](#activity-log-retention) refuses stores without shared locks, such as `array` and `null` |
| `SESSION_DRIVER` | `database` (typical) |
| `BROADCAST_CONNECTION` | `log` / `null` or `reverb` when Redis stack |

PostgreSQL uses full-text search, SQLite uses FTS5 and MySQL scans eligible sections for word prefixes. MariaDB has no keyword search driver and is [not supported for search and context until after 1.0](installation.md#requirements).

Serve Instituta over HTTPS outside localhost. Inertia history encryption requires a [secure browser context](https://inertiajs.com/docs/v3/security/history-encryption), and plain HTTP on a non-localhost host stores browser history entries unencrypted.

Browser Back and Forward to a private page perform a full reload so Instituta can check the current session before displaying the page. If the session timed out or was revoked remotely, the server refuses access. A full reload discards unsaved form edits.

## Activity log retention

A super-admin sets how long the activity log is kept in **Settings → General → Activity log retention**. Each change is recorded in the activity log with the old and new values.

| Setting | Default | Meaning |
| ------- | ------- | ------- |
| Latest entries kept per log | `2000` | The newest entries of each log (sign-ins, settings, brain and so on) are kept even past the maximum age, but permanently lose their visitor details once older than both that age and 730 days. `0` turns this off |
| Maximum age (days) | `365` | Older entries are deleted. Accepts 365 to 365,000. `ACTIVITYLOG_CLEAN_AFTER_DAYS` changes the default until the form is saved |
| Maximum entries (optional) | `25000` | Limit for the whole log, oldest entries first. Empty means no limit. The default does not apply when the maximum age is above 365 days |

Some entries are kept whatever the settings say. General activity is kept for at least 365 days, and the `auth`, `security`, `access` and `api-keys` logs for at least 730 days. Entries under a legal hold (`activity_log.retain_until` in the future) are kept until the hold ends.

**The entry limit is not a hard limit on disk space.** Minimum ages, the latest entries and legal holds take precedence. An instance that writes more than 25,000 entries a year stays above the limit, and the page says so. On MySQL 8.4, 25,000 typical entries take about 90 MB with indexes, or about 3.5 KB each.

**Old entries lose their visitor details for good.** Once an entry that the latest-entries rule keeps is older than the maximum age and 730 days, whichever is longer, the purge removes its IP address, user agent and sign-in identifier (the typed value or its hash). This applies to every log. The entry itself stays, and entries under a legal hold are not touched. Only a database backup taken before that purge can bring the values back. To keep them, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the first purge that reaches such entries. With Docker Compose, add it to `.env` and run `docker compose up -d`: a plain `restart` does not read `.env` again. Elsewhere, run `php artisan config:cache` again if you cache the configuration. You then store personal data for longer: check that your privacy notice allows it.

The scheduler purges the log daily at 03:00 UTC with the saved settings. One run processes at most 20,000 entries and stops after about 30 seconds; the next run continues. Entries it deletes and entries it reads to remove visitor details both count. A run, scheduled or by hand, also ends when it waits 5 seconds for a lock or a query takes 10 seconds (MySQL, MariaDB and PostgreSQL; on MySQL a running `DELETE` or `UPDATE` has no time limit, but a `DELETE` removes at most 1,000 entries and an `UPDATE` changes one). A scheduled run stopped this way fails: it is recorded as failed, and the next run tries again. Run `php artisan audit:prune` to continue at once. The same section shows the last result and whether the purge can run. Each scheduled run adds one `activity_purged` entry to the log. `php artisan audit:prune --dry-run` previews a purge with the saved settings, and `php artisan audit:check` explains a **Not ready** state.

### Tamper evidence

The scheduler runs `php artisan audit:seal` every hour. It links each entry to the one before it with a keyed hash, in one chain per organisation. The first run links all existing entries. No run starts if the entries not sealed yet could need more database space than `INSTITUTA_ACTIVITY_SEAL_MAX_MB` allows (100 by default). Run `php artisan audit:verify --json` from your monitoring: it exits non-zero when an entry was changed or removed outside the purge and account erasure.

The key comes from `APP_KEY`, or from `AUDIT_CHAIN_KEY` when you set a dedicated 32-byte key. After you change either one, keep the old key in `APP_PREVIOUS_KEYS` or `AUDIT_CHAIN_PREVIOUS_KEYS`. Without it, older entries no longer verify.

## Contract surfaces

| Variable | Default | Purpose |
| -------- | ------- | ------- |
| `API_KEYS_PRODUCT_PREFIX` | `ins` | Product prefix used by the API Keys deployment check |
| `INSTITUTA_MCP_RATE_LIMIT` | `60` | Per-IP rate limit for unauthenticated / keyless contract traffic (`throttle:instituta-api`). Authenticated API keys are limited only by each key's `rate_limit_per_minute` (form max 10000; default from `API_DEFAULT_RATE_LIMIT_PER_MINUTE` when unset). |
| `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` | `20` | Pre-auth per-IP limit for missing, unknown or invalid Bearer keys on `/api/v1` and `/mcp`. Accepts 1–600 and returns 429 once the bucket is full. |
| `INSTITUTA_MCP_API_KEY_MAX_LIFETIME_DAYS` | `365` | Maximum MCP API-key lifetime from issuance, configurable from 1 to 365 days |
| `MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES` | `15` | Lifetime of a newly issued MCP access token |
| `INSTITUTA_GIT_ALLOWED_HOSTS` | `github.com:443` | Comma-separated `host:port` allowlist for Git remotes and for hosts selectable when creating a Git credential |
| `INSTITUTA_LOCAL_SOURCE_ROOT` | empty | Absolute import directory for server-side local sources |
| `AI_ASSISTANT_PROVIDER` | empty | The one provider of the assistant for the whole instance. Empty, or without its key, or `openai-compatible` without an explicit `OPENAI_COMPATIBLE_URL`, keeps the assistant off whatever the switch in **Settings → AI → Models** says: `openai-compatible` (local Ollama / LM Studio at `OPENAI_COMPATIBLE_URL`), `anthropic`, `openai` or `gemini` (with their `*_API_KEY`). The key comes from the instance configuration; there are no per-organisation keys. **Settings → AI → Models** shows the provider in use. |
| `AI_PRIVATE_ORIGINS` | `http://127.0.0.1:11434` | Comma-separated list of exact numeric origins for trusted private AI endpoints. An empty value disables the allowance. |
| `AI_DAILY_PROMPT_LIMIT` | `0` | Assistant prompts per user per day; `0` = no limit |
| `AI_DAILY_TOKEN_BUDGET` | `0` | Tokens per user per day; `0` = no limit |
| `AI_EMBEDDINGS_ENABLED` | `false` | Section embeddings: hybrid search (words and meaning) in every search, plus `/api/v1/similar`. Locally: `ollama pull nomic-embed-text`, then `AI_EMBEDDINGS_ENABLED=true` and `php artisan instituta:embed` once; afterwards every sync embeds new and changed sections on the queue |
| `AI_EMBEDDINGS_PROVIDER_MODEL` | `nomic-embed-text` | Model used by the local OpenAI-compatible provider. After switching models, run `php artisan instituta:embed` to restore semantic search coverage as sections are re-embedded. |
| `AI_EMBEDDINGS_MODEL_VERSION` | `1` | Increase when changing the dimensions or replacing a model under the same name. |
| `AI_EMBEDDINGS_DIMENSIONS` | `768` | Vector size of the embedding model (`nomic-embed-text`: 768) |

Instance super-admins control MCP OAuth under **Instance → Integrations**. The audited switch is on by default. API keys remain available when OAuth is off. See the [upgrade guide](upgrade.md#mcp-oauth) if your deployment used an environment flag to disable access.

Upgrades replace `INSTITUTA_INGEST_DENYLIST` with an audited instance setting.
Re-enter any existing never-ingest denylist under **Settings → Authentication & security** before the next sync.

Full shapes: [`CONTRACTS.md`](CONTRACTS.md), [`config/instituta.php`](../config/instituta.php), [`config/ai.php`](../config/ai.php).

## Tenancy and denylist

Reads and writes are organisation-scoped (grants + API key perimeter). An instance super-admin sets the never-ingest denylist in Settings → Authentication & security (one token per line or comma-separated; default empty). It refuses matching tokens case-insensitively on name, remote URL and path, when a source is added and at every sync. Each save is recorded in the activity log with the changed keys, never the tokens.

Only an instance super-admin can register or retarget a server-side local source. Configure `INSTITUTA_LOCAL_SOURCE_ROOT` to a dedicated directory and grant the server read access to it. Registration and sync resolve source paths inside that directory. The server's private storage is excluded. Sync and proposal materialisation verify local paths and opened files while copying them into private workspaces. A changed path or symbolic link aborts the copy. Hard-linked files are skipped and logged. Git providers require explicit HTTPS URLs on `INSTITUTA_GIT_ALLOWED_HOSTS`. Link an organisation Git credential from Settings → Instance → Integrations for each private repository. Sources without a linked credential use anonymous Git access. For CLI registration, provide `INSTITUTA_API_KEY` from an instance super-admin with unrestricted owner access to the target organisation. To seed the demo agency, set the import directory to the absolute path of `database/demo` before running the seeder.

### How to organise sources

On **Add source → Review**, check the destination before saving. Choose the organisation, your own company or a client company. Add a product when the source belongs to one product. The search fields show the destinations you can manage. If you have permission to create clients or products on the Clients page, you can create them from Review.

- **Product company.** Put shared standards, decisions and packages in your own company. Put each product repository under its product. Keep client work under its client company.
- **Agency.** Put standards and playbooks at the organisation level so every inheriting client product can read them. Put client work at the client level and product repositories under their client and product. The same rules apply to products you create later. Turn off **Inherit from parent** (`inherits_from_parent`) on a product that must stay separate from the agency material. Use **Share across clients and products** only for a company-level source intended for other companies in the same organisation.

On the **Clients** page, open the product list for your own company from the page header or use **Manage products** on a client row. Changes to source sharing or default visibility require the `can-manage-source-disclosure` permission and appear in Activity.

To reassign an existing source, open it in **Settings → Sources** and choose **Move to another client or product**. You need the `can-move-sources` permission, unrestricted owner access to both scopes in the same organisation, and you [confirm your identity](identity-confirmation.md). A move reassigns the index and its history and turns sharing off. An operator with the disclosure permission can explicitly keep sharing when moving an already shared source to the company level. A move to a different company resets source trust to Untrusted and revokes personal-data approval. A permitted person can confirm a new approval in the destination before a sync imports files containing personal data there. Activity records the old and new scope, the sharing choice and any changes to trust or consent. API keys and MCP clients cannot move sources.


Publishing an accepted proposal to a Git remote requires a linked credential from the source's organisation with permission to push a review branch. For GitHub, grant the credential write access to **Contents** and **Pull requests** on the selected repository. Save the credential under Settings → Instance → Integrations, link it under Settings → Repositories, then retry any failed materialisation. Local sources create a review workspace on the server. [GitHub token permissions](https://docs.github.com/en/rest/pulls/pulls#create-a-pull-request)

## Outbound connections

The AI status check, proposal drafting, embeddings, GitHub pull request publishing, and the optional password breach check validate the destination before sending HTTP and connect to the checked address. They disable HTTP redirects and environment proxies. Git source sync, credential tests, and proposal pushes accept only allowlisted HTTPS DNS names and ports. Git exposes `http.curloptResolve` for pinning these names, so this path remains an exception to the `CURLOPT_CONNECT_TO` requirement.

The default AI allowance is the exact origin `http://127.0.0.1:11434` for local Ollama. For an Ollama or LM Studio instance on another address or port, set its provider URL and add the matching numeric origin to `AI_PRIVATE_ORIGINS`. Include the scheme and non-default port, omit the path, and use brackets for IPv6. Cloud metadata addresses are always blocked.

Inertia's renderer can connect to its server-configured endpoint, which defaults to `http://127.0.0.1:13714`, or to the Vite endpoint selected by the local hot file. These connections are pinned and private addresses are allowed for the renderer only.

The Laravel AI live stream validates named providers before connecting, but the SDK's PHP streaming transport resolves the name again. Optional Bedrock uses AWS SDK transports for streaming and credential discovery. Deployments that need transport-level egress enforcement for these paths can apply it in the runtime network policy.

## Phone notifications

A person can register a phone in **Settings → Profile → Phone notifications**, and Instituta then sends notifications to it with [Web Push](https://www.w3.org/TR/push-api/). A notification only opens a page. It is sent when an agent prepared decisions that this person must confirm, at most six times an hour. It never contains content from the brain and cannot approve anything.

There is nothing to configure. Instituta creates the key pair that identifies it to the push services ([RFC 8292](https://www.rfc-editor.org/rfc/rfc8292)) the first time it is needed, and stores it encrypted with `APP_KEY` in the database. The private key is never shown. `APP_URL` is the contact address (the VAPID subject) in every message. It must be the public HTTPS address of the instance: Apple refuses messages when it uses `http` or `localhost`.

- **On by default.** Nothing is sent until a person registers a phone. A super-admin can turn it off in **Settings → General → Phone notifications**.
- **What it needs.** HTTPS, a running queue worker, and outbound HTTPS to `fcm.googleapis.com`, `*.push.apple.com`, `*.push.services.mozilla.com` and `*.notify.windows.com`. No other host is contacted. The phone must reach the instance itself.
- **iPhone and iPad.** Notifications work from iOS 16.4, and only after adding Instituta to the Home Screen. The page explains how. A Home Screen app has its own sign-in.
- **Replacing the keys.** Run `php artisan instituta:rotate-push-keys`, for example [after a leak](runbooks/secrets.md#phone-notification-keys). It ends every registration, and each person registers the phone again.

The messages are encrypted for the phone by [`minishlink/web-push`](https://github.com/web-push-libs/web-push-php), the maintained PHP library for Web Push. It sends through the outbound guard of `qiick/laravel-outbound`, with no redirects.

## Section embeddings

Each section stores one vector per embedding model version. Set a new model version when changing dimensions or switching provider models. Run `php artisan instituta:embed` to fill missing or outdated vectors for the active model.

For native PostgreSQL vectors, install pgvector on the database server and have a database administrator run `CREATE EXTENSION vector` **before** the initial Instituta migration. The migration uses an unconstrained-dimension `vector` column, so different model versions can use different dimensions. A database without the extension uses the JSON column layout from install time. SQLite, MySQL and the PostgreSQL JSON layout compute exact cosine scores in SQL. The current item perimeter and section fingerprint are part of the same ranking query on every engine.

## Related

- [Installation](installation.md)
- [Upgrade](upgrade.md)
- [Backup](backup.md)

## Skipped file diagnostics

Brain health reports the number of skipped files to owners who can read whole-source diagnostics. Git sync keeps reporting an unchanged skipped file until it is repaired or removed. The MCP administration health view shows the count and groups warnings by reason. It omits paths and file text for those warnings.
