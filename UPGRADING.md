# Upgrading Instituta

See the [general upgrade guide](docs/upgrade.md) for all upgrade steps and other package changes.

## Revision search index

This release adds the `revision_search_terms` table, which lets pinned search (`session` or `as_of`) skip revisions without a matching word. Revisions published after the migration are indexed as they are written. Revisions published before it are not, so pinned search keeps scanning every revision until you run the backfill once:

```bash
php artisan instituta:index-revision-search
```

Run it after the upgrade, with the new release serving traffic and every process of the previous release stopped. It runs online and needs no maintenance mode: it reads revisions in batches of 100, holds each batch only for its own short transaction, and saves a checkpoint after each batch. If it stops, run it again and it continues from the checkpoint. On MySQL a second copy refuses to start while one runs. Search results stay the same before, during and after the backfill. The index takes about as much disk space as the revisions themselves: see [database sizing](docs/deployment/database-sizing.md).

## Outbound 1.0.0-rc.6

1. Back up the database and preserve `APP_KEY`. If you suspect encrypted webhook data was altered, follow the [Outbound package's replacement procedure](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.6/UPGRADING.md#encrypted-columns) before proceeding.
2. Put the instance in maintenance mode with `php artisan down`. Stop the old web processes, scheduler, and queue and delivery workers. Let in-flight work finish before installing the new build and dependencies.
3. Keep `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` unset. Run `php artisan instituta:upgrade --force --no-interaction` once against the instance. For Docker, run it in a one-off container before starting the new services.
4. After the upgrade succeeds, rebuild the configuration cache and start the web processes, scheduler and workers on the new build. The upgrade keeps maintenance mode active, including when it is cache-backed. Run `php artisan up` to admit traffic, then verify the [normal deploy checks](docs/runbooks/deploy.md#deploy-or-upgrade).

The first successful conversion commits the rewritten rows and the completion record together after `outbound:check` passes with legacy reads disabled. A failure during conversion or validation rolls back both and allows a retry. If a later upgrade reports legacy values, investigate and replace the affected data. Keep legacy reads disabled and retain the completion record.

After the conversion commits, the old release cannot read the rewritten rows. If a later deployment step fails, keep the old processes stopped and either finish on the new build or restore the pre-upgrade database backup with the original `APP_KEY` before starting the old release.
