# Incident

What to do first when the product is down, slow, or something leaked (fleet convention F30).

## First steps

1. **Is it a security incident** (a leaked secret, data seen by the wrong person, an unknown admin)? Rotate first (`secrets.md`, "After a leak"), then go on.
2. **Look:** `GET /health/ready`, `storage/logs/laravel.log` (or the log driver in `.env`), and `php artisan queue:failed`.
3. **Contain:** `php artisan down --secret=<token>` keeps users out while you can still reach the app; stopping the workers stops a runaway job (the workers do not poll `queue:pause`, to save two cache reads per loop).
4. **Recover:** roll back (`deploy.md`) or restore (`backup.md`), then `php artisan up`.

## Review queue stalls

Check the worker process and the age of pending jobs in the configured queue. `/health/ready` checks dependencies and can stay healthy while a worker is stopped. Keep the scheduler running so it can mark overdue review approvals as unapplied and notify reviewers in their Instituta inbox. When the worker returns, those decisions still require a fresh confirmation.

Instituta Core does not install the Excubia collector or schedule report pushes. Excubia's `laravel-queue-workers` check needs a worker heartbeat and pending jobs, and Excubia App receives the finding in a pushed health report. Verify this integration on a connected staging instance by starting a worker until it records a heartbeat, stopping it with a pending job, and checking for the queue finding in Excubia after the configured heartbeat threshold and report push. Restart the worker and confirm the finding clears in the next report. See the [Excubia report API](https://github.com/qiick-io/excubia-app/blob/develop/docs/API.md).

## MCP read audit

The database queue can accept an encrypted read audit after a lock timeout. The queue and the audit must use the same database connection so the job and quota charge commit together. Keep the database worker running and the database failed-job store enabled. If the audit write and this fallback are unavailable, the read returns an error.

On `brain.contract_read_audit_replay_failed`, check database and worker health, find the failed `RecordContractReadAuditJob` with `php artisan queue:failed`, and run `php artisan queue:retry <failed-job-id>` after recovery. Confirm that the audit UUID from the alert exists in `contract_calls` and the job has cleared. Job replay preserves the audit ID and does not charge quota again.

The scheduler runs `php artisan queue:prune-failed --hours=168` daily (`queue:prune-failed` on one server). Failed jobs, including encrypted replay payloads, stay for 7 days so an operator can retry them, then they are deleted.

### After an `APP_KEY` rotation without `APP_PREVIOUS_KEYS`

`RecordContractReadAuditJob` is encrypted with `APP_KEY`. After a rotation that did not keep the old key in `APP_PREVIOUS_KEYS`, queued and failed replay jobs cannot be decrypted. The worker never unserializes the job, so `failed()` does not run and `brain.contract_read_audit_replay_failed` is not logged for those rows. The instance health failed-jobs count still includes them, because it counts rows in `failed_jobs`.

To recover:

1. If the previous key still exists, put it in `APP_PREVIOUS_KEYS` and leave the active `APP_KEY` unchanged. Reload the deployed configuration before restarting workers: run `php artisan config:clear` (or rebuild the configuration cache in the deploy pipeline), or redeploy. With Docker Compose, update `.env` and run `docker compose up -d` so the `env_file` is read again; a plain `restart` does not. Then restart the queue workers and the scheduler, and retry only the identified replay job IDs with `php artisan queue:retry <failed-job-id>`. Confirm the audit UUID is in `contract_calls`.
2. If the previous key is missing from the running environment, recover the backed-up old key into `APP_PREVIOUS_KEYS` and keep the active `APP_KEY` (`backup.md`, `secrets.md`). Never replace the active key with the old one. Reload configuration and restart workers as in step 1, then retry only the identified replay job IDs. If that old key is gone, the encrypted payloads cannot be replayed: accept the lost audits and remove the undecryptable rows with `php artisan queue:forget <failed-job-id>` so the health count can fall. The daily prune also deletes them after 7 days.

## Agent lesson incident

Disable affected product recall with `php artisan instituta:lesson-recall <product-id> off`. Use the source and proposal references from restricted audit to inspect the approved revision. Withdraw unsafe lessons through the original proposal and confirm the next context and exact read omit the lesson, including for a session created before the withdrawal. Previously delivered transcripts may still contain it. For recovery from a backup, follow the [restore procedure](backup.md#restore).

Closing a lesson as fixed or replaced also stops delivery, but keeps its text. Withdraw an unsafe lesson instead.

## Who to tell

- The users affected, when their data or their work is affected, with what happened and what they need to do.
- A vulnerability in the product itself: the maintainers, privately, as `SECURITY.md` says.

## After the incident

Add an entry below, newest first, and open a PR that fixes the cause and corrects any runbook step that was wrong.

| Date | What happened | Impact | Cause | Fix (PR) |
| ---- | ------------- | ------ | ----- | -------- |
