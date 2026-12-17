# Bound MySQL perimeter work and recover database queue polling

Status Accepted

Date 2026-12-17

## Context

Concurrent keyword reads repeatedly evaluated the same eligible item set while MySQL probed different relevance tiers. A new proposal could build the proposal perimeter even when no other open proposal targeted that item. A database-backed queue worker could exit when the connection disappeared during its restart-signal lookup.

## Decision

Reuse the full eligible item set for one keyword search when it contains at most 1,024 IDs and the search runs in the same repeatable-read transaction. Larger searches use the database to enforce the existing perimeter. Check whether any overlap candidate exists before building the proposal perimeter. Every returned proposal still goes through that perimeter.

Use Laravel’s existing queue daemon, reservation and retry rules. Retain the last restart signal through recognized MySQL disconnects, and keep the daemon polling. Leave migrations in the deployment command and stop background processors before recreating a disposable database.

## Alternatives considered

Repeating authorization for each shortlist repeats work inside one read snapshot. Caching authorization across requests risks using stale grants. Replaying a job when the connection drops could run an operation whose commit already succeeded.

## Consequences

The application sends fewer perimeter queries in the measured workload. MySQL still needs enough headroom for concurrent full-text work, statement preparation and its server caches. Database service tuning belongs to the operator.

## Links

- [Bound live MySQL keyword ranking](0010-bound-mysql-keyword-candidates.md)
- [Read the vault from one MySQL snapshot](0014-repeatable-read-vault-snapshots.md)
- [Implementation pull request](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3Afix%2Fmysql-memory-and-worker-recovery)
