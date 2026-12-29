# Incident

What to do first when the product is down, slow, or something leaked (fleet convention F30).

## First steps

1. **Is it a security incident** (a leaked secret, data seen by the wrong person, an unknown admin)? Rotate first (`secrets.md`, "After a leak"), then go on.
2. **Look:** `GET /health/ready`, `php artisan excubia:check`, `storage/logs/laravel.log` (or the log driver in `.env`), `php artisan queue:failed`.
3. **Contain:** `php artisan down --secret=<token>` keeps users out while you can still reach the app; stopping the workers stops a runaway job (the workers do not poll `queue:pause`, to save two cache reads per loop).
4. **Recover:** roll back (`deploy.md`) or restore (`backup.md`), then `php artisan up`.

## MCP read audit

The database queue can accept an encrypted read audit after a lock timeout. The queue and the audit must use the same database connection so the job and quota charge commit together. Keep the database worker running and the database failed-job store enabled. If the audit write and this fallback are unavailable, the read returns an error.

On `brain.contract_read_audit_replay_failed`, check database and worker health, find the failed `RecordContractReadAuditJob` with `php artisan queue:failed`, and run `php artisan queue:retry <failed-job-id>` after recovery. Confirm that the audit UUID from the alert exists in `contract_calls` and the job has cleared. Job replay preserves the audit ID and does not charge quota again.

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
