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

## Database and stack

| Variable | Notes |
| -------- | ----- |
| `DB_CONNECTION` | `sqlite` (default), `pgsql`, or `mysql` |
| `QUEUE_CONNECTION` | `database` (minimal) or `redis` |
| `CACHE_STORE` | `database` or `redis` |
| `SESSION_DRIVER` | `database` (typical) |
| `BROADCAST_CONNECTION` | `log` / `null` or `reverb` when Redis stack |

PostgreSQL uses full-text search, SQLite uses FTS5 and MySQL scans eligible sections for word prefixes.

## Contract surfaces

| Variable | Default | Purpose |
| -------- | ------- | ------- |
| `API_KEYS_PRODUCT_PREFIX` | `ins` | Product prefix used by the API Keys deployment check |
| `INSTITUTA_MCP_ENABLED` | `true` | Set to `false` to disable HTTP MCP for the deployment |
| `INSTITUTA_MCP_RATE_LIMIT` | `60` | Per-IP rate limit for unauthenticated / keyless contract traffic (`throttle:instituta-api`). Authenticated API keys are limited only by each key's `rate_limit_per_minute` (form max 10000; default from `API_DEFAULT_RATE_LIMIT_PER_MINUTE` when unset). |
| `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` | `20` | Pre-auth per-IP limit for missing, unknown or invalid Bearer keys on `/api/v1` and `/mcp` (`FailedAttemptLimiter`). Returns 429 once the bucket is full. `0` disables. |
| `INSTITUTA_MCP_API_KEY_MAX_LIFETIME_DAYS` | `365` | Maximum MCP API-key lifetime from issuance, configurable from 1 to 365 days |
| `MCP_OAUTH_ENABLED` | `true` | Set to `false` to disable OAuth for the deployment. Administrators can manage OAuth connections from Instance → Integrations. |
| `MCP_OAUTH_CIMD_ENABLED` | `true` | Resolve public Client ID Metadata Documents when OAuth is enabled |
| `MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES` | `15` | Lifetime of a newly issued MCP access token |
| `HTTP_BASICS_IDEMPOTENCY_STORE` | `database` | Where `Idempotency-Key` records live (`qiick/laravel-http-basics`). `database` keeps them in `idempotency_records`, bounded at 1 MiB per response and 24 hours, and the scheduler prunes expired rows hourly. `cache` relies on the cache store's own expiry. Other `HTTP_BASICS_IDEMPOTENCY_*` settings keep the package defaults. |
| `INSTITUTA_AGENTS_CAN_ACCEPT_PROPOSALS` | `false` | Let agent and service keys accept other principals' proposals over REST |
| `INSTITUTA_GIT_ALLOWED_HOSTS` | `github.com:443` | Comma-separated `host:port` allowlist for Git remotes and for hosts selectable when creating a Git credential |
| `INSTITUTA_LOCAL_SOURCE_ROOT` | empty | Absolute import directory for server-side local sources |
| `INSTITUTA_INGEST_DENYLIST` | empty | Never-ingest tokens (comma-separated; matched case-insensitively on name, remote URL and path) |
| `AI_ASSISTANT_ENABLED` | `false` | In-app assistant (ask the brain, proposal drafts); nothing calls a provider while off |
| `AI_ASSISTANT_PROVIDER` | `openai-compatible` | `openai-compatible` (local Ollama / LM Studio at `OPENAI_COMPATIBLE_URL`), `anthropic`, `openai` or `gemini` (with their `*_API_KEY`) |
| `AI_DAILY_PROMPT_LIMIT` | `0` | Prompts per user per day (chat and drafts); `0` = no limit |
| `AI_DAILY_TOKEN_BUDGET` | `0` | Tokens per user per day; `0` = no limit |
| `AI_DRAFTS_MAX_TOKENS` | `2000` | Cap on one proposal draft |
| `AI_EMBEDDINGS_ENABLED` | `false` | Section embeddings: hybrid search (words and meaning) in every search, plus `/api/v1/similar`. Locally: `ollama pull nomic-embed-text`, then `AI_EMBEDDINGS_ENABLED=true` and `php artisan instituta:embed` once; afterwards every sync embeds new and changed sections on the queue |
| `AI_EMBEDDINGS_PROVIDER_MODEL` | `nomic-embed-text` | Model used by the local OpenAI-compatible provider. After switching models, run `php artisan instituta:embed` to restore semantic search coverage as sections are re-embedded. |
| `AI_EMBEDDINGS_MODEL_VERSION` | `1` | Increase when changing the dimensions or replacing a model under the same name. |
| `AI_EMBEDDINGS_DIMENSIONS` | `768` | Vector size of the embedding model (`nomic-embed-text`: 768) |

Upgrades replace `INSTITUTA_MCP_OAUTH_ALLOWED` with the audited instance setting.
Explicit deployment overrides on `MCP_OAUTH_ENABLED` and `INSTITUTA_MCP_ENABLED`
continue to take effect.

Full shapes: [`CONTRACTS.md`](CONTRACTS.md), [`config/instituta.php`](../config/instituta.php), [`config/ai.php`](../config/ai.php).

## Tenancy and denylist

Reads and writes are organisation-scoped (grants + API key perimeter). A configurable never-ingest denylist (`INSTITUTA_INGEST_DENYLIST`, comma-separated; default empty) refuses matching tokens case-insensitively on name, remote URL and path.

Only an instance super-admin can register or retarget a server-side local source. Configure `INSTITUTA_LOCAL_SOURCE_ROOT` to a dedicated directory and grant the server read access to it. Registration and sync resolve source paths inside that directory. The server's private storage is excluded. Sync and proposal materialisation verify local paths and opened files while copying them into private workspaces. A changed path or symbolic link aborts the copy. Hard-linked files are skipped and logged. Git providers require explicit HTTPS URLs on `INSTITUTA_GIT_ALLOWED_HOSTS`. Link an organisation Git credential from Settings → Instance → Integrations for each private repository. Sources without a linked credential use anonymous Git access. For CLI registration, provide `INSTITUTA_API_KEY` from an instance super-admin with unrestricted owner access to the target organisation. To seed the demo agency, set the import directory to the absolute path of `database/demo` before running the seeder.


Publishing an accepted proposal to a Git remote requires a linked credential from the source's organisation with permission to push a review branch. For GitHub, grant the credential write access to **Contents** and **Pull requests** on the selected repository. Save the credential under Settings → Instance → Integrations, link it under Settings → Repositories, then retry any failed materialisation. Local sources create a review workspace on the server. [GitHub token permissions](https://docs.github.com/en/rest/pulls/pulls#create-a-pull-request)

## Section embeddings

Each section stores one vector per embedding model version. Set a new model version when changing dimensions or switching provider models. Run `php artisan instituta:embed` to fill missing or outdated vectors for the active model.

For native PostgreSQL vectors, install pgvector on the database server and have a database administrator run `CREATE EXTENSION vector` **before** the initial Instituta migration. The migration uses an unconstrained-dimension `vector` column, so different model versions can use different dimensions. A database without the extension uses the JSON column layout from install time. SQLite, MySQL and the PostgreSQL JSON layout compute exact cosine scores in SQL. The current item perimeter and section fingerprint are part of the same ranking query on every engine.

## Related

- [Installation](installation.md)
- [Upgrade](upgrade.md)
- [Backup](backup.md)
