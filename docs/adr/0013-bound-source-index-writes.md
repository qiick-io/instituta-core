# Bound source index writes

Date 2026-12-15

[Implementation pull request](https://github.com/qiick-io/instituta-core/pull/681)

## Context

A source move updated the entire live index and rewrote every historical revision in the request transaction. MySQL full-text projection writes also expand the amount of data an import writes for each source section.

## Decision

Record the confirmed destination and actor in a short transaction. While the worker commits small pages of live and historical rows, the perimeter views and snapshot reads use the source's current scope. The final transaction switches ownership, sharing and company-bound approvals together. The source sync lease prevents a sync from racing the rewrite. Native publication shares the move's organisation and source locks and refuses writes while the move is pending. Under those locks, cutover checks for live rows, child rows and history that still need rewriting. It defers publication and retries the remaining pages if it finds any. Client export and erasure wait for a complete inventory.

The human request authorizes the move and confirms disclosure before recording the destination. The worker completes that accepted operation using its stored destination and rewrite ID, so a session ending or the actor later losing a role cannot strand partially rewritten data. A retry of a failed move requires a new human confirmation for the same destination.

On MySQL, cap ordinary import pages by item count, rows and input bytes to account for projection expansion. Keep inseparable path changes together under the existing hard limits. Write each item's projections alongside its sections and copy vault memberships in narrow pages. Queued work yields when MySQL reports elevated active threads or dirty buffer-pool pages.

## Alternatives considered

An organisation-wide transaction preserves the old and new states but retains all of the write and lock state until commit. Exposing committed pages as they arrive would let visibility depend on which table or page had already moved.

## Consequences

The source's governing rules remain available in the original scope until cutover. The scheduler recovers stale jobs. A terminal failure records its reason on the source, logs the event and leaves that scope readable. Deferrals are logged and capped for moves. Sync releases for move or database pressure use a separate exception budget, and trust promotion can finish after the rewrite. Schema changes to the projected tables must recreate their scoped read views. Code rollback requires a drained move queue so the older build cannot serve partially rewritten rows.
