# Upgrading Instituta

See the [general upgrade guide](docs/upgrade.md) for all upgrade steps and other package changes.

## Email verification and password recovery

Email-based password recovery now requires a verified address. This affects every existing account whose address is unverified, as well as future accounts with unverified addresses. The forgot-password form still shows its usual confirmation while the address is unverified, and it sends no reset email.

Before upgrading, run the following query with read-only database access to list affected accounts, including inactive accounts.

```sql
SELECT public_id, email, is_active
FROM users
WHERE deleted_at IS NULL AND email_verified_at IS NULL
ORDER BY public_id;
```

Affected users can sign in with their existing credentials and follow the verification link. If they need a new link, select **Resend verification email** on the verification prompt. If they cannot sign in, an administrator with permission to manage the account can verify the user's identity, set a temporary password in **Access → Users**, and share it through a trusted channel. The user can then sign in and verify the address. If the stored address is wrong, the administrator can correct it so the user can verify the new address.

Each personal or client export download now requires its own identity confirmation. Opening a bookmarked export URL for an export you can access opens the confirmation prompt first. The browser starts a native download after confirmation.

## Bulk gap triage

The normal upgrade adds storage for confirmed resolutions and expands the review set counters. Restart the queue workers with the rest of the application. Existing sets and gaps require no backfill.

MCP clients should follow `instituta_gaps.next_cursor` until null. Filter by kind or product when more than 5,000 gaps match. The legacy `has_older_reports` field is always false. Review sets can hold up to 2,000 entries. The [MCP contracts](docs/CONTRACTS.md#3132-instituta_gaps-and-instituta_gap_resolve) describe the new decisions, citations for narrower replies, and the reporter reply lookup.

## Qiick package updates

Outbound rc.8, HTTP Basics rc.8, API Keys rc.11 and Settings rc.8 require no new migrations. Follow the normal Instituta upgrade procedure. Review the [HTTP Basics upgrade notes](https://github.com/qiick-io/laravel-http-basics/blob/v1.0.0-rc.8/UPGRADING.md#100-rc8) if you override its configuration. API Keys now rejects credentials marked exposed and applies a shared failed-attempt limit to requests whose client address cannot be determined. See the [API Keys upgrade notes](https://github.com/qiick-io/laravel-api-keys/blob/v1.0.0-rc.11/UPGRADING.md#100-rc11).

## Laravel Access rc.13

Access rc.13 uses the existing schema. First-owner setup records the bootstrap audit entry after the setup transaction commits. The `instituta:create-user --role=super-admin` command is for the first instance administrator. After bootstrap, it reports how to recover access to an existing administrator, and `db:seed` warns and skips the optional initial account.

Later instance group writes add `group-membership`, `group-member-removal` and, when repairing the group's role assignment, `group-role-sync` entries to the `access` activity log. Membership changes advance the affected user's instance-member authorization epoch so permission checks use the new membership.

## AI draft and AI explanation removed

The **Draft with AI** and **Explain with AI** buttons are gone, with their endpoints and `AI_DRAFTS_MAX_TOKENS`. The in-app assistant only answers questions, with sources taken from its tool results. The assistant now also needs `AI_ASSISTANT_PROVIDER` set, which no longer defaults to `openai-compatible`, and the local provider needs an explicit `OPENAI_COMPATIBLE_URL`. The assistant keeps no history: each question is answered on its own, and chats can no longer be listed, reopened, continued or deleted in the app. No migration: chats stored by earlier releases stay exportable and erasable as before. See [the upgrade guide](docs/upgrade.md#assistant-ai-draft-and-ai-explanation-removed).

## Revision search index

This release adds the `revision_search_terms` and `revision_search_marks` tables, which let pinned search (`session` or `as_of`) skip revisions without a matching word. A revision counts as indexed only once its mark is written after all its words. Pinned search always scans unmarked revisions, so results stay the same while revisions are missing from the index. Revisions published after the upgrade are indexed as they are written. To index the existing ones, run once:

```bash
php artisan instituta:index-revision-search
```

Run it after the upgrade, with the new release serving traffic. It runs online and needs no maintenance mode. It reads 100 unmarked revisions at a time and prepares their words without holding locks. Each revision then commits its words and mark in its own short transaction. The run pauses while MySQL reports write pressure (the same check source syncs use). On MySQL it waits at most 5 seconds for a row lock, so source removal and erasure are never held up for long. If it stops, run it again: it continues with the revisions that are still unmarked. If it could not index some revisions, it ends with a non-zero exit code and prints how many remain. Those revisions stay searchable through the scan; check the log and run it again. On MySQL a second copy refuses to start while one runs.

Plan about 11 KB of disk per revision, measured on the 30,000-section fixture: about 177 MB for 16,000 revisions and 553 MB for 50,000. Before the backfill, check the production revision count (`SELECT COUNT(*) FROM item_revisions`) and the free disk and buffer-pool headroom. Expiring snapshots does not delete revisions, so the index grows with edits. See [database sizing](docs/deployment/database-sizing.md).

After a code-only rollback to a release without the index, revisions published by that release have no mark and stay searchable through the scan. Run the command again after you return to this release. See the [rollback runbook](docs/runbooks/deploy.md#rollback).

## Outbound 1.0.0-rc.6

1. Back up the database and preserve `APP_KEY`. If you suspect encrypted webhook data was altered, follow the [Outbound package's replacement procedure](https://github.com/qiick-io/laravel-outbound/blob/v1.0.0-rc.6/UPGRADING.md#encrypted-columns) before proceeding.
2. Put the instance in maintenance mode with `php artisan down`. Stop the old web processes, scheduler, and queue and delivery workers. Let in-flight work finish before installing the new build and dependencies.
3. Keep `OUTBOUND_ACCEPT_LEGACY_ENCRYPTION` unset. Run `php artisan instituta:upgrade --force --no-interaction` once against the instance. For Docker, run it in a one-off container before starting the new services.
4. After the upgrade succeeds, rebuild the configuration cache and start the web processes, scheduler and workers on the new build. The upgrade keeps maintenance mode active, including when it is cache-backed. Run `php artisan up` to admit traffic, then verify the [normal deploy checks](docs/runbooks/deploy.md#deploy-or-upgrade).

The first successful conversion commits the rewritten rows and the completion record together after `outbound:check` passes with legacy reads disabled. A failure during conversion or validation rolls back both and allows a retry. If a later upgrade reports legacy values, investigate and replace the affected data. Keep legacy reads disabled and retain the completion record.

After the conversion commits, the old release cannot read the rewritten rows. If a later deployment step fails, keep the old processes stopped and either finish on the new build or restore the pre-upgrade database backup with the original `APP_KEY` before starting the old release.
