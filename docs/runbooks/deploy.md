# Deploy, upgrade and rollback

Commands in order, and what success looks like after each one (fleet convention F30).

## Deploy or upgrade

1. Back up first ([backup](../backup.md)): the database and `.env`.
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

## Rollback

- **Code only** (the new release broke something, its migrations were expand-only, F21): put the previous release back, `composer install`, `php artisan optimize:clear`, `php artisan queue:restart`. The schema stays; the previous release works with it. If the failed deploy wrote a config cache, clear it too before booting the previous release.
- **Code and data** (a migration damaged data, or the release contracted a column): put the app in maintenance mode (`php artisan down`), restore the backup taken in step 1 ([backup](../backup.md)), put the previous release back, `php artisan up`.

Write down what happened in the incident record for the release.
