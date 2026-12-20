# Read the vault from one MySQL snapshot

Status Accepted

Date 2026-12-16

[Implementation pull request](https://github.com/qiick-io/instituta-core/pull/686)

## Context

A brain read held a shared organisation row lock throughout retrieval. A publication waiting for the exclusive organisation row could hold the global Access mutex while subsequent reads queued behind it. During a source draft, search and context also had to hydrate native revisions that predate a stored citation commit.

## Decision

Use the committed transaction snapshot for top-level MySQL reads at repeatable-read isolation. Read the draft marker, published vault and visible content within that snapshot. Keep the existing organisation fence on other paths. Hydrate citations with a null commit when the revision has no Git commit. [MySQL consistent nonlocking reads](https://dev.mysql.com/doc/refman/8.4/en/innodb-consistent-read.html)

Keep publication authorization inside the existing credential and Access lock order. Probe once for a complete, bounded set of eligible item IDs if the shortlist needs more authorized matches from the same full-text tier. The same full-text order, item perimeter and ranking rules determine the results. [ADR 0024](0024-bound-mysql-perimeter-work-and-recover-queue-polling.md)

## Alternatives considered

Holding the organisation fence for every read serializes retrieval against publication. Exposing live rows throughout a source draft would expose a partially published document set. Releasing the Access mutex before the proposal is committed would let authority change between validation and publication.

## Consequences

Retrieval can execute while a writer holds the exclusive organisation row lock. Once a reader has established its snapshot, it can finish with the earlier view after that writer commits. The previous shared lock serialized retrieval and those writes. A later request reads from its own snapshot. Audit foreign keys still coordinate with writes, and the Access evaluator still checks for authorization changes. InnoDB full-text uses committed postings, so a section replaced after the read snapshot began can be absent from that read until the next request.
