# Instituta product rules

Read before editing the brain module, changing an ingest source or a public contract, changing the theme, or reviewing a migration or release.

Instituta is the operating company brain. Agents and humans query brand, rules, design systems, ideas and plans under one contract across MCP, REST and Artisan, with progressive disclosure. The product lives in one app repository (`qiick-io/instituta-core`). Keep `app/Brain` self-contained and independent of the rest of the app.

- Working name: the product name may still change until legal clearance. No public publish (Packagist, GHCR, npm, domain).
- Never-ingest denylist: the instance setting `ingest_denylist` (Settings → Authentication & security), not an env value. Never proxy writes to other qiick products.
- `docs/FORMAT.md` and `docs/CONTRACTS.md` are public contracts once approved; change them only when the issue says so.
- Theme preset: **Salvia**, Instituta's own colour from the knowledge brand kit (`projects/qiick/instituta-brand.md`), shipped locally in `config/theme-presets.php` until app-ui has it as a registry preset. The standards block above still says Teal: it changes when app-ui does.
- Migrations are additive before 1.0 too (product exception, decision 2026-12-27, `docs/convention-exceptions.md`): production holds real data and is never reset, so a migration already on `develop` is never edited, renamed or deleted. A schema change is a new migration listed in `FoldedCreateMigrationsTest`. After the first tagged release `migrations-frozen` enforces the freeze.
- Visibility levels (`public` / `internal` / `restricted`) limit grants and keys. Role defaults are guest Public, member Internal, owner Restricted (`GrantOrganisationAccessAction`), overridable with an explicit ceiling (including groups via `SyncGroupBrainGrantsAction`). A source’s `default_visibility` gates the source record and sets the default and widest visibility for every item. Synced files can narrow it via frontmatter or the optional `instituta.json`. API key ceilings must narrow within a covering principal grant (`CreateApiKeyAction` / `BrainGrantData::narrowForCredential`). UI copy uses `brain.sources.visibilityMeanings` and `visibilityHelp`.
- Apply [rule and decision scope](../organising-your-brain.md#rule-and-decision-scope) after the read perimeter. Product context keeps the active authoritative exception before its fleet default and labels that default `overridden_for_product`. The fleet default stays active for other products. Use `resolution_key` to match their topic.

## Vulnerability fixes before the first public release

While Instituta has no public release and all instances are operated by the maintainer, fix vulnerabilities in a pull request to `develop`. Describe the change without reproduction instructions. The maintainer merges and deploys the fix promptly. Keep vulnerability reports private. After a public release or adoption by another operator, follow the private advisory and temporary fork process in [Operations](operations.md#f41-cve-for-every-security-advisory).

## CI-backed implementation checks

These checks live in the owning repo. Agents should read this section before adding routes, migrations or engine-specific behaviour.

### Browser write routes

`tests/Feature/Auth/IdentityConfirmationTest.php` runs two CI checks. The classification test collects every named, authenticated `POST`, `PUT`, `PATCH` or `DELETE` on the `web` stack except redirect handlers. Each name must appear in `StepUpActionService::PROTECTED` or in the `UNCONFIRMED_BROWSER_WRITES` constant for deliberate exceptions; there is no third bucket. A later assertion in the same test requires routes listed in `StepUpActionService::PROTECTED` to carry identity-confirmation middleware and routes listed in `RECENT` to carry recent-proof middleware (mostly reads such as `clients.export.download`). Add new write routes to `PROTECTED` or `UNCONFIRMED_BROWSER_WRITES` in the same pull request that registers the route. Update `RECENT` only when a route that already classifies correctly needs the recent-proof middleware instead of the default on its protected name.

### Additive migration timestamps

Before naming a new file under `database/migrations/`, list filenames on `origin/develop` and pick an ordering prefix that sorts where you intend. Duplicate prefixes already exist on `develop`; CI does not reject the prefix by itself. This is a manual merge-order precaution, not an automated gate.

### Retired Settings keys

When a `qiick/laravel-settings` definition is removed, either keep the retired keys declared (with stored values left in place) so `settings:verify` still passes and a rollback keeps data, or add an additive migration that deletes the orphaned rows before the definition disappears. See `docs/upgrade.md` (hourly lesson draft limits) and `tests/Feature/Settings/AgentLessonSettingsTest.php` for the retired-key pattern.

### PostgreSQL OAuth prune fixtures

Passport token tables use `CHAR(80)` primary keys. In PostgreSQL CI, fixture IDs must be full-width hex (see `oauthPruneFixtureId()` in `tests/Feature/PruneOAuthTokensTest.php`) so comparisons do not fail on padding. Fleet review guidance also lives in knowledge `conventions/verification-traps.md`.

### MySQL revision search index

`RevisionSearchIndexService` reads `@@GLOBAL.innodb_rollback_on_timeout` at runtime and treats a lock wait timeout (error 1205) differently when the flag is on (whole transaction rolled back) versus off (statement rolled back only). MySQL 8.4 defaults the variable to `OFF`. CI starts a second MySQL instance with it enabled to exercise whole-transaction rollback (`.github/workflows/ci.yml`). Do not document a required production value; behaviour follows whatever the server exposes.

### Source sync failure reports

When sync fails with a database error, persisted `last_sync_report` messages stay generic (`The database could not publish this source.`) rather than echoing SQL or bindings from wrapped `PDOException` or `QueryException` values. See `SourceSyncService` and `tests/Feature/RevisionSearchIndexTest.php`.
