# Installation

> **Working name.** "Instituta" is a working name and may still change until legal clearance. Do not publish Packagist, GHCR, npm or a public domain until the maintainer says so.

Instituta is a single self-hosted Laravel app (`qiick/instituta-core`): MCP, REST, Artisan and the Inertia UI in one tree.

## Requirements

- PHP 8.4+ with SQLite (default), or MySQL 8 / PostgreSQL 17
- MariaDB is not supported for search and context until after 1.0. The migrations run on MariaDB 11.4, but it has no keyword search driver: search and `instituta_context` answer `search_unsupported`, and approved lessons do not arrive with the context. `php artisan instituta:check` warns about it.
- For MySQL, at least 1 GB of database memory with the documented settings. 2 GB is recommended. [Database sizing](deployment/database-sizing.md)
- On MySQL, usage rollups run under `READ COMMITTED`. When binary logging is enabled, set `binlog_format` to `ROW` or `MIXED`. With binary logging on, `STATEMENT` makes the rollup `UPDATE` fail.
- Composer 2, Node.js 24, npm
- Optional: Redis when using the `redis` install stack (queue/cache/broadcast)

## Composer create-project (when Packagist publish is allowed)

```bash
composer create-project --no-dev qiick/instituta-core
cd instituta-core
php artisan instituta:install --no-interaction --force --app-url=https://instituta.example.com
php artisan instituta:setup-link
```

`create-project` copies `.env` and generates the app key. `instituta:install` sets the application name, URL and stack, migrates the database, and optionally builds the frontend. The default install leaves owner creation to the browser. Existing scripts can keep passing `--no-owner`.

Use `--app-name` and `--app-url` to configure the instance, `--stack=minimal|redis` to choose a stack, and `--no-npm` when you build assets separately. Run `php artisan instituta:install --help` for the full list.

The installer's `npm ci` permits locked downloads from `https://registry.npmjs.org/`. It validates the registry's DNS answers and disables dependency lifecycle scripts, audit requests and inherited npm or proxy settings. npm resolves its own downloads and follows registry redirects. Use `--no-npm` with prebuilt assets when installer egress must be fully pinned.

## First run

1. Make sure `APP_URL` is the address operators use to reach the instance.
2. Run `php artisan instituta:setup-link` on the server. Open the printed `APP_URL/setup#token=…` link within one hour. It works once, and issuing a new link replaces the previous one.
3. Enter the organisation name and the owner's details. Instituta applies the instance password policy, creates the organisation and its own company, and signs the owner in as an instance super-admin. Create scoped API keys later under **Settings → API keys**.

Opening `/setup` without a valid fragment shows the command to get one. As soon as an account exists, setup closes. Existing automation can explicitly opt into the legacy installer bootstrap with `--owner-password`. For browser setup, leave that option unset and avoid running the initial-user seeder.

## Local development (Herd)

```bash
herd link && herd secure
composer install && npm ci
php artisan instituta:install --force --no-npm   # or migrate:fresh --seed when disposable
composer run dev
```

App URL: `https://instituta-core.test` (Herd). One database per app; for a clean state use `php artisan migrate:fresh --seed` (never keep per-branch copies).

## Docker

```bash
cp .env.docker.example .env
# set APP_KEY
docker compose up --build -d
docker compose exec app php artisan instituta:setup-link
```

The Compose file publishes the app on `127.0.0.1:${APP_PORT:-8080}` only, so the plain-HTTP quick start is meant to be reachable from this machine at `http://localhost:8080`. Docker Engine 28.0.0 or newer is required for that loopback bind to stay unreachable from other hosts on the same L2 segment. On older Engine releases, hosts on the same network switch can still reach a port published to localhost.

The Dockerfile supplies a patched PHP 8.4 runtime. If you override the `PHP_VERSION` build argument, use a supported PHP release at or above 8.4.

Instituta does not force `https` on the links it generates, also in production: the Docker quick start runs in production mode at `http://localhost:8080`, and forced `https` links would break it. This is a permanent exception to the fleet rule F25 (`qiick-standards.json`). For a public installation, set `APP_URL` to the `https://` address and `TRUSTED_PROXIES` to the addresses of your TLS proxy: requests get `https` links through the trusted proxy, and mails and jobs from the queue get them from `APP_URL`.

See the README Docker section and `docker-bake.hcl`. Image publish to GHCR is maintainer-only on a `v*` tag.

## Laravel Cloud

In each environment, select PHP 8.4 or newer under **General Settings → Runtime** before deploying. Redeploy the environment to apply a runtime change. [Laravel Cloud runtime settings](https://laravel.com/cloud/docs/environments#php-runtime)

Set `APP_URL` and the database connection in the Cloud environment, then deploy and run migrations through the deploy pipeline. Run `php artisan instituta:setup-link` from the Cloud Commands tab and follow [First run](#first-run). The installer requires explicit `--write-env` before it can modify a production or runtime-managed environment, even with `--force`.

## Keeping the brain fresh

Two background processes keep the index in step with the brain repositories:

- **Scheduler:** run `php artisan schedule:run` every minute (cron: `* * * * * cd /path/to/instituta && php artisan schedule:run >> /dev/null 2>&1`). It runs `instituta:sync-due`, which queues a sync for every source whose interval has passed (`sync_interval_minutes`: 15 by default for `git` / `github`, off for `local`; change it with `instituta:source:add --sync-interval=`). A source still at the indexed commit costs only a `git fetch`. It also runs `queue:prune-failed --hours=168` daily, which deletes failed jobs older than 7 days, including encrypted contract-audit replay payloads. It seals the activity log hourly with `audit:seal`. Start the scheduler soon after the install: when the first seal of a chain covers entries more than 65 minutes old, it records an initialisation that awaits review. `php artisan audit:verify` then exits 2 and the daily purge skips that chain until a person acknowledges it, as the [upgrade guide](upgrade.md#package-releases-of-31-december) describes.
- **Queue worker:** run `php artisan queue:work --timeout=300` with `DB_QUEUE_RETRY_AFTER=360` for the database queue. Horizon with Redis is also supported. See the [Git source worker settings](runbooks/deploy.md#git-source-workers) for timeout ordering, Docker and Laravel Cloud.

For immediate updates, add a push webhook: `php artisan instituta:source:webhook <source-id>` prints the payload URL and a secret (shown once) to paste in the repository's webhook settings (GitHub: content type `application/json`, event `push`). GitHub/Gitea/Forgejo requests must be signed with `X-Hub-Signature-256` and include a delivery id (`X-GitHub-Delivery`, or `X-Gitea-Delivery` / `X-Forgejo-Delivery`); delivery ids and `sha256(body)` are claimed after signature verification, missing ids are refused with 400, identical signed bodies with a new delivery id are treated as duplicates for the replay TTL, and replay store/dispatch failures fail closed with 503. Standard Webhooks (`webhook-id` / `webhook-timestamp` / `webhook-signature`) are also accepted with a derived secret (`whsec_` + base64 of `hash_hmac('sha256', <source secret>, 'instituta-standard-webhooks-v1')`) and are preferred when both header sets are present. A holder of the source secret can still send a different signed body with a new delivery id; this is acceptable because sync ignores the body, jobs are unique per source for 600s, the endpoint is throttled, and an unchanged source costs one `git fetch`. `--disable` removes the secret. After each sync, materialised proposals whose change is now in the source are marked `merged`.

## Health

- `GET /health/live` — process up (no I/O)
- `GET /health/ready` — database (and redis when required); `503` when a check fails

## Next

- [Configuration](configuration.md)
- [Upgrade](upgrade.md)
- [Backup](backup.md)
- [MCP and REST usage](api-usage.md)
