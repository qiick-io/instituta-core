# Instituta

[![OpenSSF Scorecard](https://api.scorecard.dev/projects/github.com/qiick-io/instituta-core/badge)](https://scorecard.dev/viewer/?uri=github.com/qiick-io/instituta-core)

PHPStan at `max` runs as an advisory check for PHP alongside the existing PHP quality gate. CodeQL covers GitHub Actions and JavaScript/TypeScript.

> **Working name.** "Instituta" is a working name and may still change until legal clearance.

Instituta is a qiick product: the operating **company brain**. It holds a company's (or a freelancer's, or one person's) brand, coding rules, design systems and shadcn registries, ideas and plans, so that agents and humans query the same content under one contract. It is AI-first, and the human view is first-class too: a map of the whole brain, a reading view, the resolved view per product and a scoped graph. Content is owned by the user: qiick supplies the product, not the corpus. Intended for open source and self-hosted installs (and later qiick Cloud); **nothing is published to Packagist, GHCR, npm or a public domain until the maintainer says so**.

## One repository

`qiick-io/instituta-core` is the whole product, the same way `externa-core` is for Externa: one self-hosted Laravel app with the MCP server, the REST API, the Artisan CLI and the UI. Inside it, the brain format reader and resolver are a self-contained module, so they could be extracted later. Any extra piece added later gets a name that says what it is (for example `instituta-cli` or `instituta-sdk-php`), never a second "core".

Git is the durable store: a brain is a git repository (or a path in one), and the graph is derived from its files.

The [public MCP evals](evals/README.md) measure retrieval, citations, perimeter isolation, and untrusted evidence handling against a versioned fictional corpus.

## Status

Private beta toward the first beta tag. Decide fit: [Is Instituta right for me?](docs/use-cases.md). Shape tenancy: [Organising your brain](docs/organising-your-brain.md). Agent index: [`docs/llms.txt`](docs/llms.txt). Contracts: [`docs/FORMAT.md`](docs/FORMAT.md), [`docs/CONTRACTS.md`](docs/CONTRACTS.md). Ops docs: [installation](docs/installation.md), [configuration](docs/configuration.md), [upgrade](docs/upgrade.md), [backup](docs/backup.md), [MCP/REST](docs/api-usage.md), [troubleshooting](docs/troubleshooting.md). Changelog: [`CHANGELOG.md`](CHANGELOG.md). Kickoff for agents: [`docs/agents/cursor-kickoff.md`](docs/agents/cursor-kickoff.md).

## Install and upgrade (self-hosted)

Instituta requires PHP 8.4 or newer. See the [installation requirements](docs/installation.md) for runtime setup. Use SQLite, PostgreSQL or MySQL: MariaDB is [not supported for search and context until after 1.0](#search-drivers).

Day-to-day local development uses Laravel Herd (`https://instituta-core.test` after `herd link` / `herd secure`) and `composer run dev`.

For a fresh install (once Packagist publish is allowed by the maintainer):

```bash
composer create-project --no-dev qiick/instituta-core
cd instituta-core
php artisan instituta:install
php artisan instituta:setup-link
```

`instituta:install` configures the app, migrates the database, seeds permissions and roles, and optionally builds the frontend. Open the one-time setup link to create the first organisation and owner in the browser. Create scoped API keys later under **Settings → API keys**. See [First run](docs/installation.md#first-run).

Updates use the upgrade channel, never a second `create-project`:

```bash
php artisan instituta:upgrade
```

That clears any stale configuration cache first (re-running in a fresh process when needed), migrates, syncs permissions, clears caches and restarts the queue. It never rebuilds `config:cache`: the deploy pipeline does that with the production `APP_ENV` exported in the process environment. See [upgrade docs](docs/upgrade.md), the [deploy runbook](docs/runbooks/deploy.md), and `php artisan instituta:install --help` / `php artisan instituta:upgrade --help`.

To add another dashboard user without the web UI (for example when mail is off):

```bash
php artisan instituta:create-user
```

The first user defaults to `super-admin` and later users default to `reader`. Use `--role=super-admin` only to create the first instance administrator. Later grants require an existing instance super-admin in the Users admin page. To regain access to an existing administrator account, use **Forgot password?** on the sign-in page for a lost password or [Account recovery with a saved recovery code](docs/identity-confirmation.md#after-signing-in-with-a-recovery-code) for a lost confirmation method.

The user also gets a brain perimeter in an organisation, picked automatically when there is only one. The organisation's first person becomes its brain `owner` and later people become `member`. Pass `--first-name`, `--last-name`, `--email`, `--role`, `--organisation` (UUID or slug) and `--brain-role` (`owner`, `member`, `guest`) to supply those options. The command always prompts for the password. Users created from the Users admin page join the creating admin's organisation as members.

When explicitly running `db:seed`, `INITIAL_SUPER_ADMIN_*` configures the optional first administrator. Set a password that meets the instance password policy (15 characters or more) and differs from the default `password`. The seeder warns and skips account creation if those checks fail, the configured account exists, or instance super-admin setup is already complete.

Health probes (auth-free): `GET /health/live` (process up) and `GET /health/ready` (database, and redis when cache/queue/session/broadcasting use it; `503` when a check fails).

### Docker (image build)

```bash
cp .env.docker.example .env
# set APP_KEY
docker compose up --build -d
```

The published port is bound to `127.0.0.1`, so the local quick start is at `http://localhost:8080`. Use Docker Engine 28.0.0 or newer: older Engine releases can still expose a localhost-published port to other hosts on the same L2 segment.

Multi-arch bake (no push): `docker buildx bake -f docker-bake.hcl production`. CI pulls Docker Hub base and service images through `mirror.gcr.io`. Publishing to GHCR is **maintainer-only** on a `v*` tag; agents never push images.

## Contract surfaces

| Surface | Entry           | Notes                                                               |
| ------- | --------------- | ------------------------------------------------------------------- |
| REST    | `/api/v1/*`     | Bearer API key; OpenAPI at `/api/v1/openapi.json`                   |
| MCP     | `/mcp` (HTTP)   | Same perimeter as REST. Manage OAuth under Instance → Integrations. |
| Artisan | `instituta:*`   | Read, sync, embed, export, freeze, install, upgrade                 |
| UI      | Inertia / React | Map, tree, reading, resolved, graph, proposals, agency portal       |

Submit writes through **proposals** with `brain:write` on the key. Eligible native proposals publish immediately in **Direct** mode or with delegated publish access in **Direct for publishers** mode. Other proposals wait for signed-in review. Optional section embeddings use `AI_EMBEDDINGS_ENABLED` (off by default) and `GET /api/v1/similar`.

## Search drivers

| Driver   | Engine             | Notes                                                                                                                                       |
| -------- | ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------- |
| `sqlite` | FTS5 virtual table | Default install and Pest                                                                                                                    |
| `pgsql`  | `tsvector` + GIN   | Reference driver (PostgreSQL 17 in CI)                                                                                                      |
| MySQL    | Word-prefix scan   | Keyword search ranks eligible sections by how many distinct query terms match. An indexed FULLTEXT driver is tracked for a later milestone. |

**MariaDB is not supported for search and context until after 1.0.** It has no keyword search driver, so search and `instituta_context` answer `search_unsupported`. Lessons can be approved there but do not arrive with the context. Use SQLite, PostgreSQL or MySQL. See the [installation requirements](docs/installation.md#requirements).

## Security and tenancy

Every read and write is scoped to an organisation perimeter (grants + API key scope). Cross-tenant isolation is covered by Pest; a never-ingest denylist, set by the instance super-admin in Settings → Authentication & security, refuses matching organisations on name, remote URL and path. Do not expose a public install until HTTP security headers and a legal name clearance (`#76`) are settled.

## Licence

[MIT](LICENSE).
