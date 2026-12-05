# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30).

## Deploy or upgrade

1. Back up the database, `.env` and private file storage first. [Backup runbook](../backup.md)
2. Put the new release in place (`git checkout vX.Y.Z` or the new image) and install its dependencies (`composer install --no-dev --optimize-autoloader`, and `npm ci && npm run build` when the built assets ship with the release).
3. Run the upgrade command: `php artisan instituta:upgrade --force` (migrations, `instituta:sync-permissions`, queue restart). Success is a **zero exit status** and the line `Automated subset done.`. The upgrade **clears** any on-disk configuration cache first; if one was present, it clears it and re-runs itself in a fresh process so the steps use this release's files and the target from CLI `--env` / process `APP_ENV` — never an environment name baked into an old cache. It then re-checks the cache before migrating and runs `optimize:clear` and `queue:restart`. It does **not** run `config:cache`, `route:cache`, `event:cache`, `view:cache` or an in-process `optimize`.
   Instituta has no package `:check` commands today; when one is added, run it inside `instituta:upgrade` after the migrations and before `queue:restart`, so F2 failures reach the deploy console. Child Artisan steps inside the clear-first workflow print only the step name and exit status; re-run a failing Artisan command directly to see its full F2 remediation message.
4. Rebuild the configuration cache in the **deploy pipeline** (not in `instituta:upgrade`), only when the cache build will select the same dotenv files as production boots:
   - Set `APP_ENV` in the **real process environment** (platform / host env vars, the way Laravel Cloud injects them), not only as a key inside `.env`. A value that exists only in `.env` can make `php artisan config:cache` load `.env.production` (or another `.env.{name}`) and bake the wrong database target into the cache.
   - Use the same exported `APP_ENV` (or explicit `--env=`) for build, `config:cache` / `optimize`, and runtime.
   - After caching, verify the effective target (`php artisan about`, or `php artisan env` / a config value you know differs per environment) before treating the deploy as successful.
   - If you cannot keep those inputs identical, **leave the deployment uncached** (`config:clear` / no `config:cache`) rather than shipping a wrong cache. Laravel Cloud does not persist deploy-time cache writes into the running app, so the build must still produce the cache that will ship when you do cache.
   If Artisan fails to boot on a stale cache before upgrade runs, prefer `php scripts/clear-config-cache.php` (or delete `bootstrap/cache/config.php`) and retry. `APP_CONFIG_CACHE` pointing at a non-existent path is only a temporary bypass: clear or rebuild the real cache path before normal service.
5. Check `GET /health/live` and `GET /health/ready` both return `200`, then sign in.

## Laravel Cloud

For a new instance, run migrations in the deploy pipeline and use `php artisan instituta:setup-link` in Cloud Commands. Open the link and follow [First run](../installation.md#first-run). Manage the database connection and `APP_URL` in the Cloud environment. The installer refuses to modify the serving replica's `.env` unless explicitly passed `--write-env`.

### MySQL flex suspend / “server has gone away”

The shared MySQL flex cluster can suspend after about 300 seconds idle. Laravel's stock lost-connection handler reconnects **once** with no backoff, so the first request after wake can still 500 (`SQLSTATE[HY000]: General error: 2006 MySQL server has gone away`) from `Illuminate\Cache\DatabaseStore` inside `PreventRequestsDuringMaintenance` when `APP_MAINTENANCE_DRIVER=cache` and `CACHE_STORE=database` (sessions and the queue use the same database store by default).

Instituta registers `ResilientMySqlConnection` / `ResilientMariaDbConnection` for those drivers. With `DB_LOST_CONNECTION_RETRY=true` (default), only session-independent `SELECT` / `SHOW` statements outside a transaction reconnect within `DB_LOST_CONNECTION_RETRY_BUDGET_MS` (default 5000, under typical request timeouts), with short backoff (`DB_LOST_CONNECTION_READ_RETRIES`, `DB_LOST_CONNECTION_RETRY_BACKOFF_MS`). Writes, locking reads, Laravel or raw PDO transactions, and queries after session-level statements (`SET`, temporary tables, locks) are never replayed. PDO options disable persistent connections and set `DB_TIMEOUT_SECONDS`. On Cloud, set these explicitly on web and worker instances and verify them after `config:cache`. Prefer a non-suspending database tier when idle wake latency is unacceptable; these knobs only bridge the wake window.

### Private object storage

- Attach a private Laravel Object Storage bucket to the environment, with access on both web and queue instances. Set `INSTITUTA_FILES_DISK` to the attached private disk name. For a manually configured disk, use `INSTITUTA_FILES_DISK=s3` and set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT` and `AWS_USE_PATH_STYLE_ENDPOINT` as supplied by the provider. Keep bucket public access and any public bucket domain disabled. [Laravel Object Storage](https://laravel.com/cloud/docs/resources/object-storage)
- If an S3-compatible endpoint rejects the AWS SDK's automatic upload checksum, set `AWS_REQUEST_CHECKSUM_CALCULATION=when_required` and retry the write. [AWS SDK checksum settings](https://docs.aws.amazon.com/sdkref/latest/guide/feature-dataintegrity.html)
- The app streams brain assets, source attachments and client or product logos through its authenticated routes and rechecks access for each request. `INSTITUTA_FILES_DISK=local` stores these files under `storage/app/private` for local development. Git mirrors are replaceable scratch data. Keep the bucket in the backup and restore plan alongside the database.
- Private keys are stored under `organisations/<organisation-id>/` on the selected disk. On an existing installation, pause web writes and sync jobs before copying unscoped objects. For each company logo, prepend its company’s `organisation_id` prefix to `logo_path`. For a product logo, use the product’s parent company. Copy from the former private disk or the legacy `storage/app/public/logos/` directory. Keep the saved `logo_path` unchanged.
- For indexed assets, use the item’s `organisation_id` and `frontmatter.asset.sha256`. Copy `brain-assets/<first-two-hash-characters>/<hash>` from the former private disk to the same relative key under the organisation prefix. Copy shared hashes into each referencing organisation’s prefix. An explicit source sync can also rebuild the asset objects from their sources. Verify object contents and authenticated access before reopening traffic. Remove any legacy `public/storage` symlink and keep the original objects in a private backup through the rollback window. On a fresh install, there are no objects to copy.
- Upload a client and a product logo, sync a source with an image and a download-only attachment, and retrieve each after a web and worker redeploy. Check that unauthenticated requests and sessions outside the permitted perimeter cannot read their bytes.

### Git source workers

- Install Git with `http.curloptResolve` support. Verify `git help --config` lists `http.curloptResolve` in the worker image. The default allowlist is `INSTITUTA_GIT_ALLOWED_HOSTS=github.com:443`. Add only explicitly approved HTTPS destinations as comma-separated `host:port` entries. An empty list disables Git remotes. Keep repository URLs free of credentials. Set `INSTITUTA_GITHUB_TOKEN` to a fine-grained GitHub token with read-only Contents access to selected repositories when registering a GitHub source.
- Sync rejects disallowed DNS answers and pins Git to the approved address while keeping the original TLS hostname. Redirects, Git submodules, LFS smudge downloads and inherited proxies are disabled. Re-run a sync to recover scratch data after a failed clone or fetch.
- `INSTITUTA_GIT_TIMEOUT_SECONDS` defaults to 120 seconds for clone and fetch. `INSTITUTA_GIT_MAX_MIB` defaults to 128 MiB of repository data plus expanded checkout. Git subprocesses have a per-file OS limit, and the app checks aggregate mirror and checkout size. Provision scratch space for the prior working tree, incoming Git files and simultaneous sources. For the default limits, use a worker timeout of 300 seconds and database queue `DB_QUEUE_RETRY_AFTER=360`. Verify an approved source can sync twice and picks up a new commit on its configured branch.

### Cloudflare

- Set SSL/TLS mode to **Full (strict)**, enable **Always Use HTTPS**, and set HSTS at the edge after validating the origin certificate and HTTPS redirects. Use `APP_URL=https://instituta.lucagiardi.com` and `SESSION_SECURE_COOKIE=true`.
- Turn **Rocket Loader off** for `instituta.lucagiardi.com`. Disable Email Address Obfuscation, Zaraz, automatic analytics injection and Mirage on the hostname. Disable any other HTML transformations that rewrite or insert scripts. Allow the origin's `Content-Security-Policy`, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` and `Permissions-Policy` headers to pass through. Leave `SECURITY_CSP` unset to use the generated policy. [Rocket Loader](https://developers.cloudflare.com/speed/optimization/content/rocket-loader/)
- Bypass Cloudflare caching for application responses, including HTML, API requests and private streams. Scope any static cache rule to built, fingerprinted assets under `/build/assets/`. The origin marks HTML containing a nonce as `private, no-store`. [Cloudflare Cache Rules](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/)
- Through Cloudflare, fetch `/login` twice after passing the access gate. In the raw responses, check that `script-src` contains a different nonce each time, every executable `<script>` has the matching `nonce` attribute, and Vite scripts retain `type="module"`. Verify the CSP, HSTS and browser defense headers, that neither HTML response is a cache hit, and that login and an authenticated page render with no CSP violations in the browser console.

## Rollback

- **Code only** (the new release broke something, its migrations were expand-only, F21): put the previous release back, `composer install`, `php artisan optimize:clear`, `php artisan queue:restart`. The schema stays; the previous release works with it. If the failed deploy wrote a config cache, clear it too before booting the previous release.
- **Code and data** (a migration damaged data, or the release contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup taken in step 1 ([backup](../backup.md)), put the previous release back, `php artisan up`.

Write down what happened in the incident record for the release.
