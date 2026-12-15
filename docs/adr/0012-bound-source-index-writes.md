# Bound source index writes

Date 2026-12-15

[Implementation pull request](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3Aperf%2F666-bound-source-index-writes)

## Context

A source move updated the entire live index and rewrote every historical revision in the request transaction. MySQL full-text projection writes also expand the amount of data an import writes for each source section.

## Decision

Record a move and apply its ownership and approval changes in a short transaction. Queue the index rewrite and hide the source's content across perimeters while the rewrite is open. Commit small pages, including historical JSON and hashes, and resume from rows that already match the destination. The source sync lease prevents a sync from racing the rewrite. Client export and erasure wait for a complete inventory.

On MySQL, cap ordinary import pages by item count, rows and input bytes to account for projection expansion. Keep inseparable path changes together under the existing hard limits. Write each item's projections alongside its sections and copy vault memberships in narrow pages. Queued work yields when MySQL reports elevated active threads or dirty buffer-pool pages.

## Alternatives considered

An organisation-wide transaction preserves the old and new states but retains all of the write and lock state until commit. Exposing committed pages as they arrive would let visibility depend on which table or page had already moved.

## Consequences

The source's content is temporarily unavailable during a move. Its visibility returns when the last page commits and the move marker clears. The scheduler retries stale moves, and trust promotion can proceed after the rewrite. Code rollback requires a drained move queue so the older build cannot serve partially rewritten rows.
