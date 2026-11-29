# Upgrade

Upgrade the PHP runtime to 8.4 or newer before installing the updated Composer dependencies. On Laravel Cloud, set the environment's PHP version before deploying.

Never use `composer create-project` to update an existing install. Fetch the new code (git pull / release archive), install Composer and npm dependencies as needed, then:

```bash
php artisan instituta:upgrade --force
```

That runs the clear-first configuration workflow from the fleet upgrade standard (F35): it clears any stale config cache, re-runs itself in a fresh process if one was present, then runs `migrate --force`, `instituta:sync-permissions` (creates missing permissions, grants new ones to `admin`, emits `resources/js/enums/permission-enum.ts`), `optimize:clear` and `queue:restart`. It never rebuilds `config:cache` (or route/event/view caches): that belongs to the deploy pipeline, with `APP_ENV` exported in the process environment so the cache matches production boots. Instituta has no package `:check` commands today; when one is added it runs between migrations and `queue:restart`. It does **not** run Composer or npm. Brain tenancy ACL (grants/keys) stays separate from app-level Spatie roles.

Flags: `--no-migrate`, `--no-permissions`, `--prune-permissions`, `--force` (required when `APP_ENV=production`). See `php artisan instituta:upgrade --help`.

If Artisan cannot boot because of a stale cache, run `php scripts/clear-config-cache.php` (or delete `bootstrap/cache/config.php`) and retry; setting `APP_CONFIG_CACHE` to a non-existent path is only a temporary bypass.

## After upgrade

1. Read **Upgrade notes** in [`CHANGELOG.md`](../CHANGELOG.md) for the version you landed on.
2. Optional: `php artisan instituta:embed` if embeddings are enabled and the model version changed.
3. Confirm `GET /health/ready` returns `ok`.

## Docker

Rebuild or pull the image for the target tag, then bring Compose up. First boot may set `RUN_MIGRATIONS=true` in `.env`; afterwards you can set it false. Publishing images is maintainer-only.

## Related

- [Installation](installation.md)
- [Deploy, upgrade and rollback](runbooks/deploy.md)
- [Backup](backup.md)
- [Changelog](../CHANGELOG.md)
