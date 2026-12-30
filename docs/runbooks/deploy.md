# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30).

## Deploy or upgrade

1. Back up the database, `.env` and private file storage first. [Backup runbook](../backup.md)
   The daily activity log purge (03:00 UTC) permanently removes the IP address, user agent and sign-in identifier from kept entries older than both the maximum age and 730 days. To keep them, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before the deployment. Older versions ignore it, so you can set it early.
2. Before installing the MySQL keyword projection or upgrading its format, drain the previous release's write-capable web and queue workers. Put the new release in place (`git checkout vX.Y.Z` or the new image) and install its dependencies (`composer install --no-dev --optimize-autoloader`, and `npm ci && npm run build` when the built assets ship with the release).
   For the first deploy with Outbound 1.0.0-rc.6, follow the [drained upgrade steps](../../UPGRADING.md#outbound-100-rc6) before switching builds.
3. Run `php artisan instituta:upgrade --force --no-interaction`. It first checks `APP_KEY`, the cache locks, the activity log key and the room for sealing, and applies no migration if one fails. It has already removed the configuration cache by then, so run it in the new release's own directory. Start this release's web, queue and scheduler processes only after it succeeds. It runs migrations, permission sync, the MySQL keyword backfill when applicable, and queue restart. Success is a **zero exit status** and the line `Automated subset done.`. The upgrade **clears** any on-disk configuration cache first and re-executes in a fresh process if it found a cache. It uses this release's files and the target from CLI `--env` or process `APP_ENV`.
   `instituta:upgrade` runs `instituta:check` and the Settings schema check immediately after migrating. After permission sync it runs `optimize:clear` and the Access, AI Conversations, API Keys, Audit, HTTP Basics, Outbound and MCP OAuth checks. While cache-backed maintenance mode is active it clears the bootstrap caches and leaves the application cache in place. You can run a failing check directly to see its full remediation message. Before restarting the queue on MySQL, the upgrade backfills an unbuilt, invalidated or outdated projection. Search keeps using a ready projection of the current version throughout a routine upgrade. During a backfill, search uses the slower compatible query. Rerunning the upgrade after an interruption resumes at the last completed item batch for that version.
4. Rebuild the configuration cache in the **deploy pipeline** (not in `instituta:upgrade`), only when the cache build will select the same dotenv files as production boots:
   - Set `APP_ENV` in the **real process environment** (platform / host env vars, the way Laravel Cloud injects them), not only as a key inside `.env`. A value that exists only in `.env` can make `php artisan config:cache` load `.env.production` (or another `.env.{name}`) and bake the wrong database target into the cache.
   - Use the same exported `APP_ENV` (or explicit `--env=`) for build, `config:cache` / `optimize`, and runtime.
   - After caching, verify the effective target (`php artisan about`, or `php artisan env` / a config value you know differs per environment) before treating the deploy as successful.
   - If you cannot keep those inputs identical, **leave the deployment uncached** (`config:clear` / no `config:cache`) rather than shipping a wrong cache. Laravel Cloud does not persist deploy-time cache writes into the running app, so the build must still produce the cache that will ship when you do cache.
   If Artisan fails to boot on a stale cache before upgrade runs, prefer `php scripts/clear-config-cache.php` (or delete `bootstrap/cache/config.php`) and retry. `APP_CONFIG_CACHE` pointing at a non-existent path is only a temporary bypass: clear or rebuild the real cache path before normal service.
5. Check `GET /health/live` and `GET /health/ready` both return `200`, then sign in.

### Activity log cutover

The first deploy that brings `qiick/laravel-audit` needs the previous release out of the way, because its purge and its account erasure do not know legal holds or sealed entries. The same applies to the first deploy that adds `email_set_at` and `username_set_at` to `users`, because a release without them does not update these dates. Later deploys do not need these steps.

1. Stop the scheduler of the previous release, then its queue workers. Wait for running jobs to finish. On Laravel Cloud, turn off the scheduler and the background processes of the environment.
2. Ask administrators not to delete accounts, and everyone not to change an email or username, until step 4.
3. Deploy and run `php artisan instituta:upgrade --force --no-interaction`. If it reports `Lock wait timeout exceeded`, a transaction still holds the activity log: run it again.
4. Switch web traffic, and check that no process of the previous release is left.
5. Start the queue workers, then the scheduler. Sealing starts within the hour. Afterwards `php artisan audit:verify` must succeed.

### Scheduler during later deploys

Only one release may run the 03:00 UTC activity purge. A release can name that task differently from the one before it, and then the scheduler does not recognise it as the same task. Do not have the schedulers of two releases running at 03:00 UTC: stop the old one before you start the new one, or deploy at another time. If both run anyway, the purges cannot overlap. The second one fails or runs after the first.

## Laravel Cloud

For the package RC upgrade, save existing OAuth and CIMD opt-outs, then [remove the retired variables](../upgrade.md#laravel-cloud-environment-cleanup) before producing the configuration cache that will ship with the deployment.

For an existing instance, use `php artisan instituta:upgrade --force --no-interaction` as the deploy command in step 3. It includes the MySQL keyword backfill.

The upgrade command takes an exclusive flock on `storage/framework/upgrade/installation.lock` under **that release's** storage root. It does not stop a second upgrade from another host, Cloud Command, or environment that uses a different `storage/` tree against the same database. On Laravel Cloud, run the deploy command once per environment while the previous scheduler and workers are stopped (steps 1–2 above). Do not run `instituta:upgrade` manually against a live database while a deploy upgrade is already in progress.

The four-hours-and-five-minutes value written to the lock file and passed to `set_time_limit` is the PHP process time budget and lock-file metadata. It is not a wall-clock flock expiry; the lock is held until the upgrade process releases it or exits.

For a new instance, run migrations in the deploy pipeline and use `php artisan instituta:setup-link` in Cloud Commands. Open the link and follow [First run](../installation.md#first-run). Manage the database connection and `APP_URL` in the Cloud environment. The installer refuses to modify the serving replica's `.env` unless explicitly passed `--write-env`.

For a disposable beta database reset, stop the existing queue workers and scheduler before resetting the database. Start them again after the deploy command has finished and `php artisan instituta:check` succeeds. The existing release may keep running while the deploy command prepares the next one. [Laravel Cloud deployment lifecycle](https://laravel.com/cloud/docs/deployments#introduction)

### Database size

Choose the MySQL size and the number of PHP and queue workers with [Database sizing](../deployment/database-sizing.md). 1 GB is the minimum and 2 GB is recommended.

### MySQL flex suspend / “server has gone away”

The shared MySQL flex cluster can suspend after about 300 seconds idle. The first request after wake can hit a stale PDO handle (`SQLSTATE[HY000]: General error: 2006 MySQL server has gone away`), often from `Illuminate\Cache\DatabaseStore` inside `PreventRequestsDuringMaintenance` when `APP_MAINTENANCE_DRIVER=cache` and `CACHE_STORE=database` (sessions and the queue use the same database store by default).

Individual statements use Laravel's lost-connection handling, which reconnects once outside managed transactions. A daemon with a MySQL-backed queue, restart cache or maintenance store can recover from a disconnect, including MySQL server shutdown (`1053`). If maintenance status is unavailable, the daemon waits before reserving work. It retains the last readable restart signal during a disconnect and responds when that signal changes or is cleared. Recovery adds a 1–8 second exponential delay, then checks SIGTERM and `queue:restart` immediately before every reservation and after every restart-key lookup, resets the failure count after a healthy poll, and exits with an error after eight consecutive failed iterations so the supervisor can replace the process. Delivery is at-least-once: a reserved job is not acknowledged until it finishes, so `retry_after` can make another worker run it again. The workers do not poll `queue:pause`, so `queue:pause` and `queue:resume` refuse with an error; stop the workers to halt processing. A SIGTERM that arrives while `getNextJob` is reading the queue can still reserve one job; that matches stock Laravel, which checks `shouldQuit` after the job. Schema errors still surface. MySQL and MariaDB PDO options set `ATTR_PERSISTENT=false` and `PDO::ATTR_TIMEOUT` from `DB_TIMEOUT_SECONDS` (default 15) so the reconnect dial can wait for the flex cluster to wake. On Cloud, set `DB_TIMEOUT_SECONDS` explicitly on web and worker instances and verify it after `config:cache`.

A MySQL disconnect (`2006`) during a standalone vault read loses that transaction's snapshot. Once Laravel rolls back, Instituta can open a fresh connection and repeat the read once. The retry ends at the read boundary, before any commit or audit writes. MCP still stops admitting queries 10 seconds after it starts its database budget, including connection setup. MySQL's separate statement timer measures execution on the server, including server-side cold reads. A server-side statement timeout (`3024`) calls for identifying the slow query.

### Private object storage

- Attach a private Laravel Object Storage bucket to the environment, with access on both web and queue instances. Set `INSTITUTA_FILES_DISK` to the attached private disk name. For a manually configured disk, use `INSTITUTA_FILES_DISK=s3` and set `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, `AWS_DEFAULT_REGION`, `AWS_BUCKET`, `AWS_ENDPOINT` and `AWS_USE_PATH_STYLE_ENDPOINT` as supplied by the provider. Keep bucket public access and any public bucket domain disabled. [Laravel Object Storage](https://laravel.com/cloud/docs/resources/object-storage)
- If an S3-compatible endpoint rejects the AWS SDK's automatic upload checksum, set `AWS_REQUEST_CHECKSUM_CALCULATION=when_required` and retry the write. [AWS SDK checksum settings](https://docs.aws.amazon.com/sdkref/latest/guide/feature-dataintegrity.html)
- The app streams brain assets, source attachments and client or product logos through its authenticated routes and rechecks access for each request. `INSTITUTA_FILES_DISK=local` stores these files under `storage/app/private` for local development. Git mirrors are replaceable scratch data. Keep the bucket in the backup and restore plan alongside the database.
- New instance branding and client exports use the configured private files disk. Copy existing `branding/` objects from the former local disk to the same keys on the shared disk, or upload them again in Settings → Appearance. Download any client exports still under the legacy local export directory before replacing an instance.
- Private keys are stored under `organisations/<organisation-id>/` on the selected disk. On an existing installation, pause web writes and sync jobs before copying unscoped objects. For each company logo, prepend its company’s `organisation_id` prefix to `logo_path`. For a product logo, use the product’s parent company. Copy from the former private disk or the legacy `storage/app/public/logos/` directory. Keep the saved `logo_path` unchanged.
- For indexed assets, use the item’s `organisation_id` and `frontmatter.asset.sha256`. Copy `brain-assets/<first-two-hash-characters>/<hash>` from the former private disk to the same relative key under the organisation prefix. Copy shared hashes into each referencing organisation’s prefix. An explicit source sync can also rebuild the asset objects from their sources. Verify object contents and authenticated access before reopening traffic. Remove any legacy `public/storage` symlink and keep the original objects in a private backup through the rollback window. On a fresh install, there are no objects to copy.
- Upload a client and a product logo, sync a source with an image and a download-only attachment, and retrieve each after a web and worker redeploy. Check that unauthenticated requests and sessions outside the permitted perimeter cannot read their bytes.

### Git source workers

- Deploy the move-aware readers to all serving replicas before processing queued source moves. A failed move keeps the original scope readable and exposes its reason on the source. After resolving the reported failure, confirm a retry to the same destination.

- Install Git with `http.curloptResolve` support. Verify `git help --config` lists `http.curloptResolve` in the worker image. Keep `bin/git-askpass.sh` executable in the release (mode `755`). The default allowlist is `INSTITUTA_GIT_ALLOWED_HOSTS=github.com:443`. Add only explicitly approved HTTPS destinations as comma-separated `host:port` entries. An empty list disables Git remotes. Keep repository URLs free of credentials.
- **Organisation Git credentials:** under **Settings → Instance → Integrations**, create host-scoped tokens for the current organisation (`can-manage-git-credentials`). Secrets are encrypted at rest with `APP_KEY`, write-only in the UI (masked last four), and reach Git only through `GIT_ASKPASS` / `--config-env` (never on argv or in logs). Link a credential on each private repository form when the host matches. Expired credentials stop sync with a clear message; admins receive in-app and email reminders 14 days and 1 day before expiry (`instituta:notify-expiring-git-credentials`, scheduled daily). Revoking a credential clears its links. Sources without a linked credential sync anonymously.
- **Proposal publishing:** link a credential from the source's organisation with write access to the repository. For GitHub, it also needs permission to open pull requests. After linking or replacing the credential, retry failed proposals from the review page. Git pushes use the same approved HTTPS destination and isolated Git environment as sync.
- Sync rejects disallowed DNS answers and pins Git to the approved address while keeping the original TLS hostname. Redirects, Git submodules, LFS smudge downloads and inherited proxies are disabled. Re-run a sync to recover scratch data after a failed clone or fetch.
- `INSTITUTA_GIT_TIMEOUT_SECONDS` defaults to 120 seconds for clone and fetch. The Docker queue role uses a 300-second worker timeout and defaults to `DB_QUEUE_RETRY_AFTER=360` for the database queue. `REDIS_QUEUE_RETRY_AFTER` and `BEANSTALKD_QUEUE_RETRY_AFTER` default to 360 too. Keep the worker timeout above the Git timeout to allow for checkout and indexing. Keep the queue reservation or visibility timeout above the worker timeout.
- On Laravel Cloud, for the database queue, set `QUEUE_CONNECTION=database` and `DB_QUEUE_RETRY_AFTER=360` in the environment. Configure a **Custom worker** with `php artisan queue:work database --sleep=1 --tries=3 --timeout=300` and redeploy to apply both settings. [Laravel Cloud workers](https://laravel.com/cloud/docs/workers#custom-background-processes)
- `INSTITUTA_GIT_MAX_MIB` defaults to 128 MiB of repository data plus expanded checkout. Git subprocesses have a per-file OS limit, and the app checks aggregate mirror and checkout size. Provision scratch space for the prior working tree, incoming Git files and simultaneous sources. Verify an approved source can sync twice and picks up a new commit on its configured branch. On a disposable beta database after this schema lands, run `php artisan migrate:fresh --seed` rather than expecting an alter migration.

### Cloudflare

- Set SSL/TLS mode to **Full (strict)**, enable **Always Use HTTPS**, and set HSTS at the edge after validating the origin certificate and HTTPS redirects. Use `APP_URL=https://instituta.lucagiardi.com` and `SESSION_SECURE_COOKIE=true`.
- Turn **Rocket Loader off** for `instituta.lucagiardi.com`. Disable Email Address Obfuscation, Zaraz, automatic analytics injection and Mirage on the hostname. Disable any other HTML transformations that rewrite or insert scripts. Allow the origin's `Content-Security-Policy`, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy` and `Permissions-Policy` headers to pass through. Leave `SECURITY_CSP` unset to use the generated policy. [Rocket Loader](https://developers.cloudflare.com/speed/optimization/content/rocket-loader/)
- Bypass Cloudflare caching for application responses, including HTML, API requests and private streams. Scope any static cache rule to built, fingerprinted assets under `/build/assets/`. The origin marks HTML containing a nonce as `private, no-store`. [Cloudflare Cache Rules](https://developers.cloudflare.com/cache/how-to/cache-rules/settings/)
- Through Cloudflare, fetch `/login` twice after passing the access gate. In the raw responses, check that `script-src` contains a different nonce each time, every executable `<script>` has the matching `nonce` attribute, and Vite scripts retain `type="module"`. Verify the CSP, HSTS and browser defense headers, that neither HTML response is a cache hit, and that login and an authenticated page render with no CSP violations in the browser console.

### Known issue: MCP clients can receive Cloudflare error 1010

On Laravel Cloud and Cloudflare-fronted hosts, **Browser Integrity Check** can reject non-browser MCP clients with HTTP 403 and body `error code: 1010` before Laravel receives the request. This affects clients that use default library User-Agents such as Python `urllib`. An unauthenticated request that reaches Instituta returns HTTP 401 with a Bearer `WWW-Authenticate` header. [Cloudflare error 1010](https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-1xxx-errors/error-1010/)

Turn **Browser Integrity Check** off for the Instituta environment. If Laravel Cloud manages the edge and you cannot access the setting, send Laravel Cloud support the `CF-Ray` and timestamp and request that setting for the environment. If you manage the Cloudflare zone, use **Rules → Configuration Rules** and set **Browser Integrity Check** to **Off** (API property `bic: false`) for the Instituta hostname and exact `/mcp` path. Verify that a non-browser MCP client reaches the OAuth challenge or completes an authenticated MCP request. [Cloudflare configuration rules](https://developers.cloudflare.com/rules/configuration-rules/settings/#browser-integrity-check)

## Rollback

- Before switching to a build that predates queued source moves, pause move requests and drain queued moves with the current worker. Check that `SELECT COUNT(*) FROM sources WHERE scope_rewrite_id IS NOT NULL` returns zero. The current scheduler requeues a stale move when its queue lease expires.
- **Code only** (the new release broke something, its migrations were expand-only, F21): on MySQL, run `php artisan instituta:index-mysql-keywords --invalidate --no-interaction` from the current release before switching to a build that predates the projection or uses a different projection version. Put the previous release back, run `composer install --no-dev`, `php artisan optimize:clear` and `php artisan queue:restart`. The schema stays. The next upgrade rebuilds the invalidated projection from `item_sections`.
- **Revision search index:** a build that predates the index writes revisions without words or marks. Pinned search scans unmarked revisions, so you need no invalidation. When you return, run `php artisan instituta:index-revision-search --no-interaction` to index what the previous build published.
- **Activity log:** these limits apply when you go back to a build from before `qiick/laravel-audit`, from the moment the new release has run, even if nothing is sealed yet. Nothing in the previous build enforces them.
  - Stop the scheduler and the queue workers before you switch, and **keep the scheduler stopped** while the previous build runs. Its daily `instituta:prune-activity` ignores legal holds and deletes the proofs of account erasures. Syncs and reminders stop with it, so keep the rollback short.
  - **Do not delete accounts**, neither from Users nor from Profile. The previous build edits entries under legal hold and sealed entries.
  - **Do not change emails or usernames.** The previous build does not update the date of the change. Once the activity entry of the change is purged, that person's data export can list failed sign-ins of an earlier holder.
  - New entries are safe: the database puts them in the right chain.
  - When you return, run the upgrade, start the scheduler last and run `php artisan audit:verify`. A break on an account deleted meanwhile is permanent, so note it in the incident record.
- **Visitor details** that an activity log purge has removed from old entries do not come back with a code rollback. They need the backup taken before that purge.
- **Code and data** (a migration damaged data, or the release contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup taken in step 1 ([backup](../backup.md)), put the previous release back, `php artisan up`.

After a source imports personal data, a code-only rollback must use a build that enforces source approvals. For a build from before that feature, use a backup from before the first approval. Disabling an approval still leaves protected revisions that an older build cannot guard.

Write down what happened in the incident record for the release.
