# Upgrade

Upgrade the PHP runtime to 8.4 or newer before installing the updated Composer dependencies. On Laravel Cloud, set the environment's PHP version before deploying.

Never use `composer create-project` to update an existing install. Fetch the new code (git pull / release archive), install Composer and npm dependencies as needed, then:

```bash
php artisan instituta:upgrade --force
```

That runs the clear-first configuration workflow from the fleet upgrade standard (F35). It clears any stale config cache, re-runs itself in a fresh process if one was present, then runs `migrate --force`, `instituta:check`, `instituta:sync-permissions`, `optimize:clear`, `access:check`, `ai-conversations:check` and `queue:restart`. The deploy pipeline rebuilds the caches with `APP_ENV` exported in the process environment. Install Composer and npm dependencies before running the upgrade command.

Flags: `--no-migrate`, `--no-permissions`, `--prune-permissions`, `--force` (required when `APP_ENV=production`). See `php artisan instituta:upgrade --help`.

If Artisan cannot boot because of a stale cache, run `php scripts/clear-config-cache.php` (or delete `bootstrap/cache/config.php`) and retry; setting `APP_CONFIG_CACHE` to a non-existent path is only a temporary bypass.

## MCP OAuth

Before upgrading a deployment that set `INSTITUTA_MCP_ENABLED=false` or `MCP_OAUTH_ENABLED=false`, turn off OAuth under **Instance → Integrations** to preserve that choice. Remove the retired variables after upgrading. To keep the entire MCP endpoint unreachable, block `/mcp` at the deployment's ingress.

## Client ID Metadata Documents

The CIMD control is now **Allow Client ID Metadata Documents** under **Instance → Integrations**. It starts enabled on new installations. If the previous `MCP_OAUTH_CIMD_ENABLED` value was false, keep that value in place for `php artisan instituta:upgrade`. The upgrade saves the opt-out as an audited UI setting if no administrator choice exists. Before the first upgrade, the legacy opt-out also keeps CIMD off while the UI setting is absent. After upgrading, remove the retired variable and use `php artisan mcp-oauth:check` to confirm the state. While the retired key is still set to off, CIMD stays off even if the UI setting allows it, and the check fails.

## Proposal decisions

Remove calls to `PATCH /api/v1/proposals/{id}` from clients that accept or reject proposals. Authenticated API keys receive `403 forbidden` for either decision, and MCP has no decision tool. Continue submitting proposals through REST or MCP and direct a signed-in reviewer to **Review → Proposals** to decide them. Delete the retired `INSTITUTA_AGENTS_CAN_ACCEPT_PROPOSALS` variable from `.env`.

## Native publishing

Existing API keys and OAuth grants with `brain:write` can now publish native changes immediately in a **Direct** scope, subject to the creator's current permissions. With one active human member and no explicit publishing rule, the organisation defaults to Direct. To retain review for every native write, select the relevant organisation, company or product and choose **Always review** in **Review → Proposals → Native publishing** before resuming connected clients. Child scopes inherit the nearest explicit rule unless they have one of their own.

A reviewer can decide an older web draft when its submission audit is available. If that audit has expired, submit a new draft in the web editor.

## In-app assistant and security headers

`AI_ASSISTANT_ENABLED` is retired. The assistant is now the audited **Turn on the in-app assistant** switch under **Settings → AI → Models**, off on every install until an administrator turns it on, so an install that set the variable to `true` turns it on again there. `SECURITY_HEADERS_ENABLED` is retired too: the browser defence headers are always on, and their values stay tunable with `SECURITY_X_FRAME_OPTIONS`, `SECURITY_REFERRER_POLICY`, `SECURITY_PERMISSIONS_POLICY` and `SECURITY_CSP`. Remove both variables from `.env` after upgrading.

## Source ownership

The standard upgrade syncs `can-move-sources` and adds it to the built-in Admin role. Review which operators should have this permission. Grant `can-manage-source-disclosure` to operators who should change source sharing or default visibility. The Add source Review step now requires an explicit destination. See [How to organise sources](configuration.md#how-to-organise-sources).

MCP callers of `instituta_source_update` must omit `default_visibility`. People change visibility and sharing in **Settings → Sources**. The tool still supports sync schedules and the existing trust and personal data workflows.

## Source visibility

Pause source syncs and let running syncs finish before upgrading. The standard upgrade adds the visibility declaration column and immediately caps existing items, revisions, changes and aliases at their source’s setting. This visibility change uses an additive migration and preserves existing data in place.

Existing imports keep any narrower visibility until their next sync. That sync rereads the files and applies the source default to files without a declaration. Before resuming syncs with workers running the new code, review sources set to Public if those files should stay Internal. Set a narrower source level or declare the file or repository visibility. To apply the new default immediately after reviewing a source, run `php artisan instituta:sync <source> --full`.

## Recreate an earlier beta database

The 1.0 connector and native publishing schema is folded into the existing create migrations. Confirm the database is disposable before following the reset procedure below. Recreate existing source registrations and Git credentials after resetting and reimport their content.

Pre-release schema changes such as `proposals.materialisation_attempt` are folded into their create migrations. `instituta:check` validates live table and column names, supported native base types, and nullability for ordinary columns even when those migrations are already recorded. Type comparisons ignore string length limits, and generated columns are checked for presence and base type. An upgrade exits with `beta schema drift: reset the database (docs/upgrade.md)` if this check fails. Run `php artisan instituta:check` directly to identify the differences.

After installing the new code and Composer dependencies, confirm that `.env` points to the disposable beta database, then run `php artisan migrate:fresh --drop-views --seed`, `php artisan instituta:upgrade` and `php artisan api-keys:check`. Use `--drop-views` so MySQL also drops leftover brain perimeter views.

Recreation deletes every table and all data in that database. Reimport sources, re-enter Git credentials under Settings → Integrations, issue fresh API keys, and reconnect OAuth clients on the new installation. An installation that must keep its data needs a verified conversion before deploy.

### Idempotency-Key columns (#379)

The `proposals` and `gap_reports` create migrations add `idempotency_key`, `idempotency_fingerprint` and a unique `(api_key_id, idempotency_key)` index. Recreate an earlier disposable beta database using the steps above; `instituta:check` reports the missing columns as schema drift.

### Incremental Git source sync (#561)

The index create migration includes per-item Git blob metadata and the original targets of shortened links. Recreate an earlier disposable beta database using the steps above. To rebuild the index and screen a registered source again, run `php artisan instituta:sync <source> --full`. Add `--queue` to run the rebuild in a background worker.

### Source sync drafts and vault publication (#556)

The create migrations for vaults, item revisions, aliases, and item changes now include the sync draft state and the published change view. A beta database that already ran those migrations needs recreation before the updated application or its queue workers can use the schema. Back up anything you need, confirm that `.env` selects the disposable Instituta beta database, then run `php artisan migrate:fresh --drop-views --seed` and `php artisan instituta:upgrade`. Add `--force` to both commands when `APP_ENV=production`. Run `php artisan instituta:setup-link`, recreate the first owner, and reimport the sources.

## Brain perimeter candidate views (#503)

A beta database that already ran `2026_11_30_000000_create_brain_perimeter_views` before typed candidates were folded into that create migration has `brain_perimeter_records` but not the fourteen `brain_*_candidates` views. Brain reads then fail closed with SQL errors. Instituta is still unreleased, so there is no in-place upgrade: confirm `.env` points at the disposable database, run `php artisan migrate:fresh --drop-views --seed`, then `php artisan instituta:setup-link` and recreate the first owner. `instituta:check` (and `access:check`) fail with that reset path until the views exist.

## After upgrade

1. Read **Upgrade notes** in [`CHANGELOG.md`](../CHANGELOG.md) for the version you landed on.
2. Optional: `php artisan instituta:embed` if embeddings are enabled and the model version changed.
3. Confirm `GET /health/ready` returns `ok`.

An upgraded instance with an existing user stays closed to first-run setup. If the upgraded instance has no users, run `php artisan instituta:setup-link` and follow [First run](installation.md#first-run). Setup uses the existing settings table, so this feature requires no database recreation.

## Docker

Rebuild or pull the image for the target tag, then bring Compose up. First boot may set `RUN_MIGRATIONS=true` in `.env`; afterwards you can set it false. Publishing images is maintainer-only.

## Shared company sources

A company-level source with **Share across clients and products** enabled can be read from other companies and their products in the same organisation. Visibility, area, folder and personal-data limits still apply. Products with **Inherit from parent** turned off stay isolated. The first run of `php artisan instituta:upgrade` clears every legacy sharing flag before enabling cross-company reads. Re-enable sharing on the intended company sources after the upgrade. Later upgrades preserve the new choices.

## Related

- [Installation](installation.md)
- [Deploy, upgrade and rollback](runbooks/deploy.md)
- [Backup](backup.md)
- [Changelog](../CHANGELOG.md)
