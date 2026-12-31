# Upgrade

Upgrade the PHP runtime to 8.4 or newer before installing the updated Composer dependencies. On Laravel Cloud, set the environment's PHP version before deploying.

Never use `composer create-project` to update an existing install. Fetch the new code (git pull / release archive), install Composer and npm dependencies as needed, then:

```bash
php artisan instituta:upgrade --force
```

That runs the clear-first configuration workflow from the fleet upgrade standard (F35). It clears any stale config cache and re-runs itself in a fresh process if one was present. It applies migrations, checks the app and Settings schema, syncs permissions, clears caches, then runs the package validation commands before restarting queue workers. The deploy pipeline rebuilds the caches with `APP_ENV` exported in the process environment. Install Composer and npm dependencies before running the upgrade command.

Flags: `--no-migrate`, `--no-permissions`, `--prune-permissions`, `--force` (required when `APP_ENV=production`). See `php artisan instituta:upgrade --help`.

If Artisan cannot boot because of a stale cache, run `php scripts/clear-config-cache.php` (or delete `bootstrap/cache/config.php`) and retry; setting `APP_CONFIG_CACHE` to a non-existent path is only a temporary bypass.

## First-owner settings

Take a pre-upgrade database snapshot and stop the previous build's web and queue workers before running the normal upgrade. The migration converts the old `setup.first_owner` closure marker and keeps pending setup links and setting history. Unexpected non-null scalar values other than `true` at the retired value version are preserved for inspection. `settings:verify` flags those rows. Check the original backup before correcting the setting.

For an original version-2 settings export from before this upgrade, use `php artisan instituta:settings-import <file> --dry-run` to validate it. Run the same command without `--dry-run` to restore to an empty settings table. It converts the first-owner row in a private temporary copy and preserves the original export. For archives over 4 MiB, older archive formats, or edited exports that cannot be converted, restore with the exporting build on an isolated instance, run the upgrade there, then export again. Use `settings:import` for the newly exported archive.

### Rolling back first-owner settings

If the installation has no user rows, the previous build treats `{"is_closed":true}` as open setup. Keep traffic paused and restore the pre-upgrade snapshot before starting that build on such an installation. Follow the [rollback runbook](runbooks/deploy.md#rollback).

## Expired OAuth tokens

A new daily task, `instituta:prune-oauth-tokens`, deletes the OAuth tokens and authorization codes of AI clients 30 days after they expire. Nothing deleted them before, so **the first run after the upgrade (00:00 UTC by default) deletes the whole backlog**. It deletes 500 rows at a time and commits each batch, and an interrupted run continues the next day. To see how many rows will go, run `php artisan instituta:prune-oauth-tokens --dry-run` first. Connected AI clients stay connected. Only a database backup brings the rows back.

## Package releases of 31 December

This update adopts Access 1.0.0-rc.15, API Keys 1.0.0-rc.12, Audit 1.0.0-rc.17, HTTP Basics 1.0.0-rc.10, MCP OAuth 1.0.0-rc.12, Outbound 1.0.0-rc.9 and Settings 1.0.0-rc.9.

1. Stop the scheduler and the queue workers during the deploy. `instituta:upgrade` runs the new additive Outbound migration, which creates the `webhook_worker_time` table, and then the package checks.
2. `instituta:upgrade` runs `audit:verify`. Audit now signs a record when its evidence migration initialises a chain, and when the first seal of a chain covers entries more than 65 minutes old. Such a record awaits review: `audit:verify` exits 2 until it is acknowledged, and the daily purge skips that chain. The upgrade finishes and prints one acknowledgement call per pending record. An install that already ran the evidence migration with Audit 1.0.0-rc.14 to rc.16 normally gets no record from it.
3. After the deploy, run `php artisan audit:verify --json` and read `initialisations`. For each record with `"is_acknowledged": false`, compare the chain with the protected backups or exports, then record the review once per record from trusted maintenance code, for example in `php artisan tinker`, with a non-blank reason and the stored user who did the review. Use `null` for the instance chain:

   ```php
   use App\Models\User;
   use Qiick\Audit\Audit;

   Audit::acknowledgeChainInitialisation(null, 4, '', User::query()->where('email', 'reviewer@example.com')->firstOrFail());
   ```

   Acknowledge only records dated at this deploy, or at the first seal of a chain created after a scheduler outage. Treat any other record as an incident: check the deploy log and the `migrations` table before you acknowledge it. Run `php artisan audit:verify --json` again: it must exit 0. Monitoring that treats every non-zero exit of `audit:verify` alike sees exit 2 as a failure until then.
4. `Audit::acknowledgeHistoricalBreak()` now also takes a reason and the stored reviewer: `Audit::acknowledgeHistoricalBreak($organisationId, $position, $reason, $reviewer)`.
5. MCP OAuth refuses redirect URIs with raw spaces, control or invisible characters, invalid ports or trailing dots, and refuses a stored client with such a URI at sign-in and token use. Nothing flags these clients, so list them after the deploy, in `php artisan tinker`:

   ```php
   Laravel\Passport\Client::query()->where('revoked', false)->get()->filter(fn ($client) => collect($client->redirect_uris)->contains(fn ($uri) => ! is_string($uri) || ! app(Qiick\McpOAuth\RedirectUriGuard::class)->isAcceptableForRegistration($uri)))->map(fn ($client) => [$client->id, $client->name, $client->redirect_uris])->values()->all();
   ```

   An empty list means no client is affected. For each listed client, ask its owner to connect the AI client again with a valid redirect URI (for example `http://localhost:8080/` instead of `http://localhost.:8080/`). Then run `php artisan mcp-oauth:check`.
6. HTTP Basics refuses to boot with a camelCase key in `config/cors.php`. Instituta's file uses snake_case keys only; keep it that way in a customised copy.

[Access](https://github.com/qiick-io/laravel-access/blob/v1.0.0-rc.15/UPGRADING.md#from-100-rc14-to-100-rc15), [Audit](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.17/UPGRADING.md#from-100-rc16-to-100-rc17), [HTTP Basics](https://github.com/qiick-io/laravel-http-basics/blob/v1.0.0-rc.10/UPGRADING.md#100-rc10), [MCP OAuth](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.12/UPGRADING.md#100-rc12) and [Outbound](https://github.com/qiick-io/laravel-outbound/blob/1.0.0-rc.9/UPGRADING.md#to-100-rc9) upgrade guides.

## Audit 1.0.0-rc.16

This release includes the rc.14 fix for GHSA-c6mc-4387-6jgj. Upgrade promptly.

1. Stop the scheduler during the deploy so `audit:seal` and the daily purge do not run while the migration does. Keep every key that sealed retained entries in `APP_KEY`, `APP_PREVIOUS_KEYS` or `AUDIT_CHAIN_PREVIOUS_KEYS`.
2. `instituta:upgrade` runs an additive migration. It adds `activity_log.retention_digest` and the `audit_chain_evidence` table, then signs the legal holds of sealed entries and records a checkpoint for each chain in one transaction. If the backfill fails, nothing is recorded and the next run starts again. If the backfill committed but the migration was not marked as run, the next run checks the existing evidence the same way `audit:verify` does and finishes without changes. If that check fails, it stops and lists the findings: run `php artisan audit:verify --json` and investigate before migrating again. Database backups include the new table.
3. `instituta:upgrade` then runs `audit:verify`. It aborts on a break. If the only findings are historical gaps awaiting attribution and review (missing seal positions that no retention receipt explains, recorded by the migration), the upgrade finishes and prints each gap with the review step below, also when it continued in a fresh process because the configuration was cached. It includes one acknowledgement call per chain with an empty reason for you to fill in. Until the review is recorded, `php artisan audit:verify --json` lists the gaps under `reviews` and exits 1, and the daily purge skips those chains.
4. Attribute each listed range with the backups, exports or purge records from before the upgrade, and review it. Then record one acknowledgement per chain from trusted maintenance code, for example in `php artisan tinker`, with a non-blank reason and the stored user who did the review. Use `null` for the instance chain, and pass the `first_position` values of the report you reviewed:

   ```php
   use App\Models\User;
   use Qiick\Audit\Audit;

   // Write what you compared and what you found between the quotes. The package refuses an empty reason.
   Audit::acknowledgeHistoricalGaps(null, [1], '', User::query()->where('email', 'reviewer@example.com')->firstOrFail());
   ```

   Run `php artisan audit:verify --json` again: it must pass. A break that you have preserved and investigated is acknowledged with `Audit::acknowledgeHistoricalBreak($organisationId, $position, $reason, $reviewer)`. [Audit upgrade guide](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.16/UPGRADING.md#from-100-rc15-to-100-rc16)
5. Place new legal holds with `Audit::placeLegalHold()`, never by writing `retain_until` directly. Instituta itself does not write holds.

The daily purge now skips a chain with a recorded break or an unreviewed historical gap, and keeps purging the others. Settings then shows the last purge as failed, and the job reports the skipped chains in the application log.

## Package security releases of 27 December

These releases fix GHSA-7rvv-w5rp-w6m2 (Access), GHSA-h4cv-jrq6-fh72 (MCP OAuth) and GHSA-m74w-v24f-9vjr (Outbound). Upgrade promptly.

- **Outbound.** Pause the queue workers during the upgrade. `instituta:upgrade` runs the new additive migration, which adds the `webhook_encryption_conversions` table and records the conversion that the rc.6 cutover already finished. Instituta sends no outbound webhooks and sets no per-call HTTP deadlines, so the package's new `proc_open` requirement does not apply. [Outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.7/UPGRADING.md#to-100-rc7)
- **MCP OAuth.** Instituta has no screen for blocking redirect hosts. If you blocked hosts in the package's tables some other way, block each one again after the upgrade so the current policy applies to existing clients. [MCP OAuth upgrade guide](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.11/UPGRADING.md#100-rc11)
- **Access.** No schema change. `permission.teams` is already a boolean. Rebuild the configuration cache and restart long-lived workers. [Access upgrade guide](https://github.com/qiick-io/laravel-access/blob/v1.0.0-rc.10/UPGRADING.md#from-100-rc9-to-100-rc10)

## Package release candidates of 26 December

- **Outbound.** Follow the [one-time Outbound cutover](../UPGRADING.md#outbound-100-rc6) before switching builds. Later upgrades validate existing webhook data with legacy reads disabled.
- **API Keys.** Quota windows restart once. Switch web and worker processes together and keep Laravel's scheduler running so expired counters in database cache stores are pruned. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.9/UPGRADING.md#100-rc9)
- **Audit.** Use the package's read-only query to find previously erased entries whose JSON PHP cannot decode. For any entry tied to an earlier account erasure, repeat the audit erasure with the original identifiers. Instituta already includes API key UUIDs among those identifiers, so the separate rc.10/rc.11 batch issue does not require rerunning its erasures. [Audit upgrade guide](https://github.com/qiick-io/laravel-audit/blob/v1.0.0-rc.12/UPGRADING.md#find-erased-entries-that-php-cannot-decode)
- **Settings.** If an rc.5 or older process erased a user or deleted an organisation after `settings_group_revisions` had been added, repeat the erasure or use the package's cleanup query once all processes are upgraded. Scripts parsing `settings:verify` should account for one JSON line per failing row. [Settings upgrade guide](https://github.com/qiick-io/laravel-settings/blob/v1.0.0-rc.7/UPGRADING.md#100-rc6-to-100-rc7)

## Credentials of deactivated accounts

The normal upgrade revokes any API keys and connected MCP apps left on inactive accounts. If connected app revocation is incomplete, the upgrade finishes the other steps and exits with status `4`. Rerun it to finish revocation. Reactivated users create new keys and authorize apps again.

## MariaDB

MariaDB is not supported for search and context until after 1.0, because it has no keyword search driver. The upgrade runs, but search and `instituta_context` keep answering `search_unsupported`. Lessons can be approved there but do not arrive with the context. Run `php artisan instituta:check` to see whether this applies to your connection. For search and context, use SQLite, PostgreSQL or MySQL.

## Editor and trash folders

Syncs no longer read `.obsidian/`, `.trash/` and the settings folders of other editors. The first sync after the upgrade removes their live items, but the text stays in the history. After that sync, run `php artisan instituta:purge-skipped-folders` to list what came from [the skipped folders](FORMAT.md#21-what-is-never-ingested). It asks before it removes the items, their history and their entries in the change feed. In a console without prompts it only lists, and `--force` removes. The files in the repositories stay as they are. Copies of images and documents stay in the private file storage, where no page links to them. Revoke any key or token that was in a listed file.

## Proposals of an app you connected again

Before this release, connecting an agent again, for example to add permissions, stopped every proposal and lesson draft it had left open. Approving one failed with "current access".

Run the normal upgrade. The migration adds the empty column `replaced_by_api_key_id` to `api_keys`. Then `php artisan instituta:upgrade` records which connection replaced each earlier one of the same person and app, and says how many it linked. Those proposals can be approved again without a new submission. The step fills only empty links, writes an activity entry (`oauth_grant.replacements_linked`) with the affected proposals, and does nothing on later runs. With `--no-migrate`, run the migration first.

Proposals of a connection or key that you revoked yourself stay stopped. Reject them, or ask the agent to propose them again. The previous release ignores the new column, so a rollback needs no schema change.

## Activity log retention

Run the normal upgrade. The migration adds the `qiick/laravel-audit` columns and indexes to `activity_log` and keeps every row. On MySQL the current release can keep writing meanwhile. On PostgreSQL the indexes are built without blocking writes, but adding one generated column rewrites the table and blocks it for that step. If a long transaction holds the table, the migration stops after five seconds instead of blocking writes. Run the upgrade again to continue.

Check these settings before you deploy. The upgrade checks them again, and `APP_KEY`, before the first migration. If one is wrong, no migration is applied:

- **`CACHE_STORE` must be `database` or `redis`**, with the same store and prefix on every process. The upgrade refuses `array` and `null`.
- **`ACTIVITYLOG_ENABLED=false` and `ACTIVITYLOG_BUFFER_ENABLED=true` stop a production boot.** Remove them if you set them.
- **`AUDIT_CHAIN_KEY` must not be blank.** Leave it unset, or supply a 32-byte key.

The saved maximum age is kept. The newest 2,000 entries of each log now stay even past that age. The `security`, `access` and `api-keys` logs are kept for at least 730 days, as `auth` already was. A default limit of 25,000 entries applies unless your maximum age is above 365 days. [Retention settings](configuration.md#activity-log-retention)

The scheduler now purges the log at 03:00 UTC. `instituta:prune-activity` is gone, so use `audit:prune` in any external cron.

**Switching over.** Use the [drained deploy](runbooks/deploy.md#activity-log-cutover): stop the scheduler and the queue workers, upgrade, then start the new release. Entries the previous release still writes meanwhile join the chain of their organisation.

The first `audit:seal` runs within an hour of the new scheduler starting and links all existing entries. Sealing needs up to 2.8 KB of database space per entry. The upgrade and every seal refuse to run when the entries not sealed yet need more than 100 MB, about 37,000 entries. Check the free space of the database, then raise `INSTITUTA_ACTIVITY_SEAL_MAX_MB`.

**Rolling back** needs no schema change, but the previous release can damage the evidence even before the first seal. [Follow the rollback steps](runbooks/deploy.md#rollback).

Failed sign-ins now store a keyed hash of the typed email or username. The hash is a pseudonym: the application can match it to an account. Older entries keep the typed value until the purge deletes them.

## Phone notifications

Run `composer install` and `php artisan migrate`. The release adds the library `minishlink/web-push` and the table `web_push_subscriptions`. Existing data does not change.

There is nothing to configure: the switch in **Settings → General** is on, and the app creates its keys on first use. [Details](configuration.md#phone-notifications). Allow the listed push services in your outbound firewall if you filter traffic. If you replaced the content security policy with `SECURITY_CSP`, it must allow the service worker and the manifest: `worker-src 'self'; manifest-src 'self'`.

## Brain usage history

Run the normal upgrade. It adds columns to `contract_calls` and creates the daily usage tables. Recording starts with the new release. Calls made before it are counted by day, without a client label or sections. The first rollup counts all existing calls in small batches. Sections are stored as hashes keyed with `APP_KEY`, so a [key rotation](runbooks/secrets.md#brain-usage-after-an-app_key-rotation) starts new section histories.

**Brain calls are now deleted after 13 months.** They were kept for the organisation's lifetime before. Session replay and the personal data export no longer show older calls. Export them before upgrading if you must keep them longer. A call is deleted only after the daily totals include it. Daily totals are kept for 25 months. The scheduler runs `instituta:roll-up-brain-stats` every hour and `instituta:prune-brain-stats` every day. Use `php artisan instituta:prune-brain-stats --dry-run` to see what a prune would delete.

## Admin changes over MCP

Run `php artisan migrate`. It adds `brain_areas`, which holds the display names of areas, and `mcp_admin_changes`, which holds retry records. No existing key or connected app receives `admin:write`. Create a new key, or connect the app again, and choose it there.

The migration also extends the decision set tables for [changes that a person confirms](CONTRACTS.md#3137-instituta_admin_prepare). Keep the scheduler running so it can clear expired change details every minute. On MySQL and MariaDB, it retries locked entries on its next run. A key with `admin:write` can prepare invitations, role changes and shorter retention, and only its creator can confirm them.

## Brain value dashboard

Run `php artisan migrate`. It adds `brain_client_type_groups` and one index each on `brain_item_days`, `proposals` and `gap_reports`. The **Value** and **Activity** tabs of the Dashboard read the daily totals, so they need the scheduler. They show data from the day recording started. Items count as never used only after 90 measured days.

## Hourly lesson intake

Take a database snapshot before running the normal upgrade. The migration creates the per-key bucket table. The three retired daily-limit settings stay stored and declared, so `settings:verify` passes and a rollback to the previous release keeps their values. They no longer apply. Organisation owners can set the hourly rate and burst in **Settings → Brain → Agent lessons**. With no explicit setting the defaults are 30 per hour and a burst of 10.

## Agent lesson recall

Run the normal upgrade, then run `php artisan instituta:backfill-account-erasure` to remove lesson records linked to accounts already erased. Reviewers can read retained older lessons in **Review → Lessons**. An approval from before pinned evidence was required is ineligible for recall. Submit a fresh draft with current task records to replace it. Recall is [on by default](#agent-lessons-on-by-default). Use `php artisan instituta:lesson-recall <product-uuid> off` to stop it for a product. For an activity-scoped pilot key, set `--lesson-activity` when issuing a product credential through `instituta:key:create`.

The normal upgrade adds product and activity defaults to context sessions. A session opened before the upgrade can reuse its selectors from the opening context audit record when that record is available.

The proposal review page shows the current recall status. If a rule the lesson depends on changed, suspend the lesson and then approve and resume after checking the current evidence and policy. Expired lessons or lessons with changed evidence need a fresh draft. Existing signed approvals remain valid through application key rotation while their signing key is listed in `APP_PREVIOUS_KEYS`.

An approval depends on the rules the lesson cites and those of its area, no longer on every rule of the product. `php artisan migrate` signs the approvals that are valid at that moment again on these terms. Keep the previous application key in `APP_PREVIOUS_KEYS` until it ran. A lesson that already asked for a new review before the upgrade still needs one, because the old signature does not say which rule changed.

Before reopening a restored instance, run `php artisan instituta:quarantine-restored-lessons --force` while requests and workers are isolated. It removes restored lesson payloads, occurrences, submissions and delivery records and switches capture, recall and automatic draft signals off as the default of every organisation. Reconcile later user erasures and client offboarding before reopening access. [Backup and restore runbook](runbooks/backup.md#restore)

## Agent lesson drafts from signals

Run the normal upgrade to add the draft source and duplicate signature to lessons, and the tables for task records, submissions and review times. Older drafts without pins require a new submission with current evidence before approval. All four signals are [on by default](#agent-lessons-on-by-default). Turn one off with `php artisan instituta:lesson-drafts <product-uuid> <signal> off`.

Two rules now apply to every lesson. The person who issued the submitting key cannot approve it while another eligible reviewer exists. Lessons that quote a credential inside a sentence are refused, and an already approved one with such text is no longer recalled.

Duplicate signatures use `APP_KEY`. After a key rotation, a repeated report opens a new draft instead of being counted on the old one.

## Canonical lesson drafts

Take a database snapshot before running the normal upgrade. The migration adds nullable proposal links, case metadata and review evidence binding. Existing drafts and published lessons keep their IDs.

After migration, run `php artisan instituta:backfill-lesson-cases`. Follow its `--after` cursor until it reports completion. A batch can be rerun after an interruption. Only readable, exact and unexpired legacy drafts with attributable tasks are linked. The original IDs and submission receipts stay available for authorised links and retries. Conflicting and unverifiable drafts remain available for individual review. Backfilled origin cases retain the draft’s known evidence pins. Unknown legacy pins and signals stay unset. Refresh any open lesson decision previews after upgrading.

## Agent lessons on by default

From this version capture, recall and all four draft signals are on for every product, with 3 automatic drafts a day, and products follow the defaults of their client and organisation. A person still approves every lesson before an agent receives it, in every publishing mode.

- A product with at least one stored lesson setting keeps exactly what its page showed. The migration stores its unset switches as off. To let it follow the defaults, open **Settings → Agent lessons** and turn on **Use the defaults of …**, or use **Apply to all products of …** on the client or organisation.
- A product that nobody configured starts with everything on. To avoid that, set the organisation to off under **Settings → Agent lessons** right after the upgrade.
- An instance that was restored and quarantined with an earlier version has no stored switches, so its products start with everything on too.

## Agent lesson outcomes and endings

Run the normal upgrade. It adds two tables and four nullable columns, and changes no existing lesson. Cases recorded earlier have no date and no operator. They count towards the three cases of a rule, but not towards the two operators, and the effect report leaves them out of its periods. Outcome reports and endings need the product's capture switch, which stays as it is.

Operator hashes use `APP_KEY`. Keep the previous key in `APP_PREVIOUS_KEYS` during a rotation. Without it, cases from before the rotation no longer count towards the two operators. They never count as another person. The next account erasure clears hashes that match nobody.

## qiick package release candidates

**25 December candidates.** Run the standard upgrade and restart long-lived workers.

- **MySQL and MariaDB:** the upgrade widens `activity_log.description`. It copies the whole table, and every request or job that logs an event waits until the copy ends. Externa measured 85 seconds on MySQL with 1.9 million entries. Deploy in a quiet period if your log is large. If the migration cannot get its lock within 5 seconds it stops. Run the upgrade again.
- `php artisan audit:check` fails on MySQL and MariaDB until that column is widened.
- If you roll back on MySQL or MariaDB, `instituta:check` of the previous version reports the widened column as `beta schema drift`, and its `instituta:upgrade` stops. The previous version works with the wider column: **do not reset the database.**

**24 December candidates: before you deploy, run `php artisan settings:verify` on the version you have now.** The new Settings package no longer reads secrets in the formats of its betas (`v2` and `laravel-v1`). If it reports secrets without row binding, run `php artisan settings:reencrypt` and verify again, still on the old version. Do not deploy while it reports any.

On the old version the command can also say `1 settings rows failed verification.` That is the marker `native_section_anchors_reindexed`, which an earlier `instituta:upgrade` wrote and the old version does not know. It holds no secret, `settings:reencrypt` does not change it, and the new version accepts it. If the command counts more than one row, find out why before you deploy. After the upgrade, `php artisan settings:verify` must pass. [Legacy secrets](https://github.com/qiick-io/laravel-settings/blob/v1.0.0-rc.6/UPGRADING.md#legacy-secrets)

Then run the standard upgrade and restart long-lived workers. It runs two migrations:

- Two indexes on the MCP OAuth token tables. PostgreSQL blocks writes to them while it builds the indexes.
- A new table, `settings_group_revisions`. Existing settings do not change.

Also check these changes:

- The app does not start when `API_KEYS_ROTATION_GRACE_HOURS` is above `API_KEYS_ROTATION_MAX_GRACE_HOURS`. If you set the maximum to 0, set the grace to 0 too.
- `php artisan api-keys:check` now warns when the API key limits share the default cache store, because `cache:clear` then resets them. The warning does not stop the upgrade. To give them their own store, see the [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.8/UPGRADING.md#100-rc8).
- While the cache store is unreachable, the MCP OAuth endpoints and `/mcp` answer 503 instead of 500. Update monitoring that expects the 500.
- A new password that is only spaces, the account's own email address, or a repeated word such as `instituta` is refused, also with digits or symbols added to the address or word.

For the 22 December candidates, let in-flight outbound attempts finish before switching builds. Review custom outbound limits and destinations against the updated validation, then run the standard upgrade and restart the delivery workers together with the rebuilt configuration. [Outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.4/UPGRADING.md#to-100-rc4)

Before upgrading, review stored API-key origin wildcards against the refreshed Public Suffix List. Keys with wildcards over newly listed suffixes will be rejected. Replace affected wildcards with explicit allowed origins. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.4/UPGRADING.md#100-rc4)

API Keys `1.0.0-rc.5` fixes a security advisory (GHSA-xv4f-7x24-x8gj). It adds no migration. Restart all web processes and workers together, because they share the counter of failed API key attempts. Run `php artisan api-keys:check`: it now fails when the cache store cannot count or lock those attempts. `CACHE_STORE=database` and `redis` both work. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.5/UPGRADING.md#100-rc5)

API Keys `1.0.0-rc.6` adds no migration. `php artisan api-keys:check` now checks the store that the limiter really uses, behind `failover` and memoized stores, and fails in production for `array`. `CACHE_STORE=database` and `redis` both work. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.6/UPGRADING.md#100-rc6)

API Keys `1.0.0-rc.7` fixes GHSA-q7j7-787f-6jrg and adds no migration. The package now refuses an allowlist entry that covers the whole IPv4-mapped block, such as `::ffff:0:0/96`, which used to allow every IPv4 address. A key that holds one is refused from every address. Before you deploy, list the affected keys with the query in the upgrade guide and replace each one with a new key that lists the IPv4 addresses or ranges it needs. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.7/UPGRADING.md#100-rc7)

Audit `1.0.0-rc.8` adds no migration, but **the first purge after the upgrade (daily at 03:00 UTC) permanently removes data from old entries**. Entries that **Latest entries kept per log** keeps lose the IP address, user agent and sign-in identifier once older than both the maximum age and 730 days. Entries under a legal hold are not touched. To keep the values, set `AUDIT_KEEP_VISITOR_DETAILS=true` in the environment before you upgrade (with Docker, in the `.env` of the Compose file). Rolling back the code does not bring the values back. That needs a database backup taken before the purge. Do not deploy between 02:50 and 03:10 UTC. [Retention settings](configuration.md#activity-log-retention)

Instituta deletes expired OAuth tokens itself, with the daily `instituta:prune-oauth-tokens`. Remove `passport:purge` from any external scheduler: it deletes everything in one statement, and `--revoked` or a short `--hours` also removes the rows that detect a reused refresh token. [MCP OAuth upgrade guide](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.7/UPGRADING.md#100-rc7)

MCP OAuth and Settings can be upgraded from `1.0.0-rc.1` to `1.0.0-rc.2` in place with `php artisan instituta:upgrade --force`. This update requires no schema changes.

Back up the database, then use the standard upgrade command. It keeps existing API keys, OAuth grants, settings and webhook records. Before switching traffic, drain workers from the previous build. For a rollback to a build before `1.0.0-rc.1`, restore the previous writer's `api_keys` defaults (`token_version=1`, `hash_algorithm='sha256'`) and allow null timestamps on `settings.created_at` and `settings.updated_at`. The two Instituta package-adoption migrations can roll back those specific contracts while keeping the added columns and tables. Keep the package migration history.

The Settings package operates on the existing settings table. `settings:export` now emits decoded JSON values. Instituta stores Git credentials and AI provider secrets separately from the settings table, so this upgrade has no legacy Settings ciphertext to re-encrypt. Keep the existing application key available for those separate stores.

### Laravel Cloud environment cleanup

If the installation uses `MCP_OAUTH_ENABLED` or `MCP_OAUTH_CIMD_ENABLED`, keep those variables set through `php artisan instituta:upgrade --force`. Composer install hooks and the asset build run with these variables set. The upgrade keeps OAuth off in its maintenance process and commits any legacy off choice to Settings with an audit entry. After the upgrade succeeds, remove the variables, then clear and rebuild the config and route caches before serving traffic or starting workers. A config cache built with a retired switch still blocks normal boots after the variable is removed. If an older cache blocks Artisan, clear it with `php scripts/clear-config-cache.php` and retry. If you already removed an off value, restore it for the upgrade or save the off choice under **Instance → Integrations** on the previous build.

Remove the other retired variables from Laravel Cloud and any build or worker overrides before the new build boots. An empty value still counts as set.

- Normal application boot refuses `MCP_OAUTH_ENABLED` and `MCP_OAUTH_CIMD_ENABLED` until the cutover above is complete. Remove `MCP_OAUTH_MIGRATIONS_CLIENT_ORGANISATION_TRIGGER` before the upgrade. If you used the trigger override, carry its value into `mcp-oauth.migrations.client_organisation_trigger` in the product config. Remove any custom `mcp-oauth.cimd.enabled` key.
- Remove `MCP_OAUTH_COMPANION_ENABLED` and `MCP_OAUTH_REVOCATION_ENABLED` if present. The RC defaults to Companion off and revocation on. Review any custom overrides before rebuilding config and route caches. [MCP OAuth upgrade guide](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.2/UPGRADING.md)
- Outbound boot refuses `OUTBOUND_WEBHOOK_AUTO_DISABLE`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NO_SUCCESS_DAYS`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_MIN_CONSECUTIVE_FAILURES`, `OUTBOUND_WEBHOOK_AUTO_DISABLE_NOTIFY_OWNER`, `OUTBOUND_WEBHOOK_RESPECT_RETRY_AFTER`, `OUTBOUND_WEBHOOK_RETRY_PRESET`, `OUTBOUND_WEBHOOK_RETRY_JITTER`, `OUTBOUND_WEBHOOK_TIMEOUT_SECONDS` and `OUTBOUND_WEBHOOK_DEFAULT_MAX_CONCURRENCY`. Remove `OUTBOUND_MAX_REDIRECTS` if present. [Outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.1/UPGRADING.md#to-100-rc1)
- HTTP Basics no longer reads its `HTTP_BASICS_SECURITY_ENABLED`, `HTTP_BASICS_BASELINE_ON_API_ROUTES`, `HTTP_BASICS_X_FRAME_OPTIONS`, `HTTP_BASICS_REFERRER_POLICY`, `HTTP_BASICS_PERMISSIONS_POLICY`, `HTTP_BASICS_CSP_MODE`, `HTTP_BASICS_CSP`, `HTTP_BASICS_CSP_REPORT_ONLY`, `HTTP_BASICS_CSP_REPORT_URI`, `HTTP_BASICS_CSP_PROFILE`, `HTTP_BASICS_CSP_NONCE`, `HTTP_BASICS_HSTS_MAX_AGE_SECONDS`, `HTTP_BASICS_HSTS_SUBDOMAINS` or `HTTP_BASICS_HSTS_PRELOAD`. Remove those if present and move any intentional package-level overrides to PHP config. Its personal-data timestamps are now ISO 8601 UTC strings. [HTTP Basics upgrade guide](https://github.com/qiick-io/laravel-http-basics/blob/v1.0.0-rc.1/UPGRADING.md#security-headers-are-configured-in-code)
- For `API_KEYS_FAILED_ATTEMPTS_PER_MINUTE` and `API_KEYS_DEFAULT_RATE_LIMIT_PER_MINUTE`, replace a zero override with a supported positive integer or delete it to use the package defaults.

After the deploy, confirm that `php artisan mcp-oauth:check` shows the saved OAuth and CIMD state.

### Package release candidates of 21 December 2026

From the 17 December package set, deploy with `php artisan instituta:upgrade --force --no-interaction`. This update adds no migrations and requires no production database reset or manual database change. Keep the existing application key and Passport signing keys. Switch all OAuth issuer replicas to the new build together and restart long-lived workers.

MCP OAuth now uses a different format for authorization codes and refresh tokens. Clients with a pre-upgrade code or refresh token receive `invalid_grant` and must connect again once. Existing grants are retained, and signed access tokens remain usable until expiry or revocation. The same credential-format restriction applies in reverse if you roll back to the previous build. [MCP OAuth upgrade guide](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.6/UPGRADING.md#100-rc5)

Rejected password sign-ins use a 500 ms minimum credential-check duration. If you tune `auth.timebox_duration`, use an integer from `500_000` to `5_000_000` microseconds and measure the full failed verification path on the slowest deployment class. [Laravel Access adoption guide](https://github.com/qiick-io/laravel-access/blob/v1.0.0-rc.5/docs/adoption.md#password-sign-in)

JSON settings with a number outside the finite float range now read as their declared default. Run `php artisan settings:verify` to identify any affected rows, then correct them through the application. Review any custom published package configuration before rebuilding the caches. [Settings upgrade guide](https://github.com/qiick-io/laravel-settings/blob/v1.0.0-rc.4/UPGRADING.md#100-rc3-to-100-rc4)

API Keys `1.0.0-rc.3` queues one job per expiry notice that implements `ShouldQueue`, and the package command `api-keys:notify-expiring` reports a separate `queued` count. Instituta schedules `instituta:notify-expiring-keys`, whose `ApiKeyExpiringNotification` already implements `ShouldQueue`. [API Keys upgrade guide](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.3/UPGRADING.md#100-rc3)

Outbound `1.0.0-rc.3` requires in-flight webhook attempts to finish and all delivery workers to restart together. A single Laravel Cloud deploy handles both. A `Retry-After` delay over the cap exhausts delivery with `retry_after_exceeds_cap`. Negative values for `outbound.webhooks.retry_jitter_seconds` or `outbound.webhooks.retry_after_cap_seconds` prevent boot. [Outbound upgrade guide](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.3/UPGRADING.md#to-100-rc3), [Laravel Cloud deployments](https://laravel.com/cloud/docs/deployments#introduction)

### Package release candidates of 17 December 2026

This release moves Laravel Access to `1.0.0-rc.4`, MCP OAuth to `1.0.0-rc.4`, Settings to `1.0.0-rc.3`, API Keys, HTTP Basics and Outbound to `1.0.0-rc.2`. Apart from the identity confirmation tables described below, there is no schema or configuration change. Outbound now needs Guzzle 7.19.1 or later, which Instituta already ships.

The personal data export changes shape. Every cell is now a scalar or `null`:

- In `packages."qiick/laravel-settings"`, `value` and `metadata` are JSON text. Pass them to a JSON parser to read their structure. A secret setting is `"value": null` with `"is_secret": true`.
- In `packages.instituta.users`, the withheld password and two-factor rows carry `"is_secret": true` in place of `"secret": true`.

Update any script that reads the downloaded file or the output of `instituta:export-personal-data`.

### Shared identity confirmation (Laravel Access 1.0.0-rc.4)

Run `php artisan migrate` before serving requests with the new version. The migrations add the `access_step_up_states` and `user_recovery_code_generations` tables. Existing accounts, authenticators and browser sessions keep their data. All application nodes must share the application key, the database, a server-side session store and the rate limiter store. `SESSION_DRIVER=cookie` is not supported. Leave `SESSION_CONNECTION` unset: **Settings → Sessions** and signing out other browsers work only when the `sessions` table is on the application's default database connection, because a browser is signed out in the same transaction that uses up the confirmation.

What changes for people:

- **Settings → Security**, **Settings → Sessions** and the personal data export ask for confirmation again the first time after the upgrade. A confirmation lasts five minutes. `AUTH_PASSWORD_TIMEOUT` is capped at 300 seconds.
- Sensitive actions ask for a fresh confirmation when submitted. The list and the accepted methods are in [Confirm your identity](identity-confirmation.md).
- Accounts with a passkey or an authenticator app can no longer confirm an email change, a password change, account deletion or a source trust decision with the password alone. Accounts with only a password still can.
- Account deletion asks for the typed account name in place of the password.
- Source trust, source moves, personal-data approval and requests from agents no longer have a password field. The typed source name for **Rules to follow** stays.
- A sign-in with a recovery code opens **Account recovery**. The person must set up an authenticator app again or add a passkey before sensitive pages and actions work. Finishing replaces the recovery codes and disconnects connected apps.
- Passkey-only accounts get recovery codes when they add their next passkey, and can replace a lost passkey with one of them.
- **Replace authenticator app** keeps the current authenticator active until the new app's code has been verified. A forced Fortify enable for an already confirmed account now starts a five-minute replacement in that browser. Complete it through the existing confirmation endpoint before using the replacement to sign in. Successful replacement signs out the account's other browsers and keeps the browser that verified the new app signed in.
- Instituta emails the account after an email or confirmation-method change, and after signing a browser out for five failed confirmations. Check that outgoing mail works.

- Adding, editing or removing a Git connection asks for confirmation, and so does attaching, changing or detaching the connection of a source. Adding a private repository asks once, when the token is first checked: that confirmation also covers the expiry step and adding the source with the new connection, in the same browser for five minutes.
- Removing the second reviewer from a publishing rule asks for confirmation. Other edits to a rule do not.
- An account without a password cannot remove its only passkey.

Raising a source to **Rules to follow**, including an agent's request for it, approving an app, revoking another person's app and revoking another person's sessions need a passkey, or the password with an authenticator code. An administrator who has only a password must set up one of these under **Settings → Security** first.

Instituta has no single sign-on. If you add a linked identity provider later, its sign-in only counts for these actions when the ID token carries `mfa` or `hwk` in `amr`, or an `acr` value agreed for that issuer in `access.step_up.oidc_mfa_acr`. Accounts whose provider sends no such evidence, and that have no local passkey or authenticator app, lose access to the sensitive actions above until one is configured.

A reverse proxy may keep using HTTP Basic authentication in front of Instituta. Requests that carry a bearer token or an `X-Api-Key` header are refused on these pages and actions.

To roll back, deploy the previous code and dependencies together and leave the two new tables in place.

### MCP OAuth 1.0.0-rc.3

Browser-bound consent requires a public HTTPS `APP_URL`. The Docker example's HTTP URL is for local setup. Before using Connected apps on a self-hosted install, terminate TLS at a reverse proxy, preserve the public host, and configure `TRUSTED_PROXIES` with the proxy's literal IP addresses as seen by Laravel. Use a comma-separated list. Keep the application listener private and have the edge replace incoming forwarding headers with its own, including `X-Forwarded-Proto: https`. Laravel Cloud uses Laravel's managed ingress handling when `TRUSTED_PROXIES` is unset. Restart authorizations opened before the upgrade.

To approve an app or revoke one as an organisation administrator, confirm with a user-verified passkey or your password and a confirmed authenticator code. Enroll one of these methods under **Settings → Security** if needed. Deny stays available on the consent page. If an approval fails validation, correct the selection and confirm your identity again to submit it.

An organisation owner can manage grants for the organisation they own. Instance super-administrators can select any organisation. Changing or resetting a password expires unused confirmation proofs. Existing app grants remain active until revocation or an account-wide security action such as signing out other browsers, revoking sessions, disabling or resetting two-factor authentication, completing factor recovery, resetting a password by email, or an administrator setting a password.

Completing factor recovery, resetting a password by email, or having an administrator set a password also revokes API keys owned directly by the affected user. This prevents a personal key issued during a compromise from retaining access after recovery. Keys owned by separate organisation or agent principals stay active, including keys the person created for an agent.

Instituta currently has no staff impersonation interface. Any integration that impersonates a user must set the browser session's `impersonated_by` key to the original actor for the entire impersonation session. The confirmation flow and protected actions refuse such sessions.

## Proposal decisions

Remove calls to `PATCH /api/v1/proposals/{id}` from clients that accept or reject proposals. Authenticated API keys receive `403 forbidden` for either decision, and MCP has no decision tool. Continue submitting proposals through REST or MCP and direct a signed-in reviewer to **Review → Proposals** to decide them. Delete the retired `INSTITUTA_AGENTS_CAN_ACCEPT_PROPOSALS` variable from `.env`.

## Gap review over MCP

Run `php artisan migrate` to add the gap result, citation, evidence and retry tables, and a keyed content hash for open native creates that lets a retry find its draft. Existing API keys and connected apps do not receive the new `brain-review` permissions. To use the gap tools, a scope owner creates a key with **Review with your agent (MCP tools)** or connects the app again and selects it. [Contract](CONTRACTS.md#3132-instituta_gaps-and-instituta_gap_resolve)

## Reviews over MCP

Run `php artisan migrate` to add the decision set tables, and keep the scheduler running: it deletes sets 30 days after they expire. `brain-review:read` and `brain-review:write` now also cover open proposals. A key that holds one of them can read the changed text of the proposals its creator may review, and with write it can prepare decisions. Revoke keys that should only see gaps. [Contract](CONTRACTS.md#3135-instituta_reviews-and-instituta_review_prepare)

## Native publishing

Existing API keys and OAuth grants with `brain:write` can publish eligible ordinary native changes immediately in a **Direct** scope, subject to the creator's current permissions. With one active human member and no explicit publishing rule, the organisation defaults to Direct. To retain review for every native write, select the relevant organisation, company or product and choose **Always review** in **Review → Proposals → Native publishing** before resuming connected clients. Child scopes inherit the nearest explicit rule unless they have one of their own.

After upgrading, MCP and REST submissions that affect governing native content or increase document trust wait in Review → Proposals in both Direct modes, including when a credential has `brain-publish:write`. Clients can use the existing `outcome: "queued_for_review"` and `review_url` to hand the draft to a signed-in reviewer. The `routing_reason` can now be `governing_requires_review` or `trust_increase_requires_review`. A queued submission has no published revision until approval.

New native documents start as untrusted notes, including in an authoritative store. Update importers to declare `type`, `trust` and optional rule `severity` when an eligible publisher needs governing content. The native store's current trust still caps document trust. Native create paths fold to lowercase, so use the path returned by the tool for later writes. If a batch is retried, send the same `Idempotency-Key` UUID and documents. [MCP proposal contract](CONTRACTS.md#310-instituta_propose--post-proposals)

If MCP requests fail on Laravel Cloud or a Cloudflare-fronted host with HTTP 403 and `error code: 1010`, turn off Browser Integrity Check for the Instituta environment. [Troubleshooting](troubleshooting.md#mcp-returns-http-403-with-cloudflare-error-1010)

The upgrade marks older web drafts from their submission audit, so a reviewer can still decide them after that audit expires. If a draft had no audit left at the time of the upgrade, submit a new draft in the web editor.

## Assistant: AI draft and AI explanation removed

**Draft with AI** in the propose drawer and **Explain with AI** on a proposal are gone, with their `POST /ai/drafts` and `POST /ai/proposals/{proposal}/explanation` endpoints and `AI_DRAFTS_MAX_TOKENS`. Write proposals in the drawer or with your own agent over MCP. The in-app assistant stays: it only answers questions with read tools and lists under each answer the sources its tools returned, linked to the brain. It is available only when `AI_ASSISTANT_PROVIDER` names a provider with its URL or key in the instance configuration **and** the switch under **Settings → AI → Models** is on. `AI_ASSISTANT_PROVIDER` no longer defaults to `openai-compatible`: set it explicitly if you use the assistant, for example `AI_ASSISTANT_PROVIDER=openai-compatible` with an explicit `OPENAI_COMPATIBLE_URL` for the local endpoint. The switch keeps its value. The assistant no longer keeps a history: each question is answered on its own, the page shows the questions and answers of the current page view only, and the conversation list, reopening, continuing and deleting chats (`GET /ai/conversations`, `GET` and `DELETE /ai/conversations/{conversation}`, and `conversation_id` on `POST /ai/chat`) are gone. OpenAI and Azure OpenAI requests always send `store: false`; remove `OPENAI_STORE` and `AZURE_OPENAI_STORE` from `.env`. Chats stored by earlier releases are not deleted and need no migration: they stay in the personal export and are removed by erasure, user deletion and `AI_CONVERSATIONS_RETENTION_DAYS` as before. Remove `AI_DRAFTS_MAX_TOKENS` from `.env` if you set it.

## In-app assistant and security headers

`AI_ASSISTANT_ENABLED` is retired. The assistant is now the audited **Turn on the in-app assistant** switch under **Settings → AI → Models**, off on every install until an administrator turns it on, so an install that set the variable to `true` turns it on again there. It also needs a provider in `AI_ASSISTANT_PROVIDER` (see [above](#assistant-ai-draft-and-ai-explanation-removed)). `SECURITY_HEADERS_ENABLED` is retired too: the browser defence headers are always on, and their values stay tunable with `SECURITY_X_FRAME_OPTIONS`, `SECURITY_REFERRER_POLICY`, `SECURITY_PERMISSIONS_POLICY` and `SECURITY_CSP`. Remove both variables from `.env` after upgrading.

## Source ownership

The standard upgrade syncs `can-move-sources` and adds it to the built-in Admin role. Review which operators should have this permission. Grant `can-manage-source-disclosure` to operators who should change source sharing or default visibility. The Add source Review step now requires an explicit destination. See [How to organise sources](configuration.md#how-to-organise-sources).

MCP callers of `instituta_source_update` must omit `default_visibility`. People change visibility and sharing in **Settings → Sources**. The tool still supports sync schedules and the existing trust and personal data workflows.

## Source visibility

Pause source syncs and let running syncs finish before upgrading. The standard upgrade adds the visibility declaration column and immediately caps existing items, revisions, changes and aliases at their source’s setting. This visibility change uses an additive migration and preserves existing data in place.

Existing imports keep any narrower visibility until their next sync. That sync rereads the files and applies the source default to files without a declaration. Before resuming syncs with workers running the new code, review sources set to Public if those files should stay Internal. Set a narrower source level or declare the file or repository visibility. To apply the new default immediately after reviewing a source, run `php artisan instituta:sync <source> --full`.

## Recreate an earlier beta database

The 1.0 connector and native publishing schema is folded into the existing create migrations. A database that ran the legacy Git schema requires a reset before this version can serve requests or run workers. There is no in-place converter for the old Git credentials, source registrations, webhook verifiers or native batch history. Confirm the database is disposable before following the reset procedure below.

Pre-release schema changes such as `proposals.materialisation_attempt` are folded into their create migrations. `instituta:check` validates live table and column names, supported native base types, and nullability for ordinary columns even when those migrations are already recorded. It also rejects the retired `git_credentials` table and the `sources.git_credential_id` and `sources.webhook_secret` columns. Type comparisons ignore string length limits, and generated columns are checked for presence and base type. An upgrade exits with `beta schema drift: reset the database (docs/upgrade.md)` if this check fails. Run `php artisan instituta:check` directly to identify the differences.

After installing the new code and Composer dependencies, confirm that `.env` points to the disposable beta database, then run `php artisan migrate:fresh --drop-views --seed`, `php artisan instituta:upgrade` and `php artisan api-keys:check`. Use `--drop-views` so MySQL also drops leftover brain perimeter views.

Recreation deletes every table and all data in that database. Before cutting over, stop old workers and verify backups and any needed exports, especially native content. Keep the backup and its encryption keys in separate protected stores. An installation that must keep its original source or batch identities needs a verified conversion before deploying this version.

After resetting, recreate sources and enter Git credentials under Settings → Sources → Connections. Reconfigure each signed push webhook with the new source URL and secret from `php artisan instituta:source:webhook <source>`. Issue fresh API keys and reconnect OAuth clients. Rollback requires restoring the matching database backup and application version before resuming workers.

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
