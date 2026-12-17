# Bound MySQL perimeter work and recover database queue polling

Status Accepted

Date 2026-12-17

## Context

Concurrent keyword reads repeatedly evaluated the same eligible item set while MySQL probed different relevance tiers. A new proposal could build the proposal perimeter even when no other open proposal targeted that item. A database-backed queue worker could exit when the connection disappeared during its restart-signal lookup.

## Decision

If an overfetched page contains too few visible results, try once to reuse the full eligible item set when it contains at most 1,024 IDs and the search runs in the same repeatable-read transaction. Larger searches use the database to enforce the existing perimeter. Check whether any overlap candidate exists before building the proposal perimeter. Every returned proposal still goes through that perimeter.

Use Laravel’s existing queue daemon, reservation and retry rules. Keep the last readable restart signal through a disconnect and honor a changed or cleared signal once the cache responds. Pause reservations if a MySQL disconnect leaves the maintenance state unknown. Back off and exit after eight failed iterations if the database stays unreachable. Leave migrations in the deployment command and stop background processors before recreating a disposable database.

## Alternatives considered

Repeating authorization for each shortlist repeats work inside one read snapshot. Caching authorization across requests risks using stale grants. Replaying a job when the connection drops could run an operation whose commit already succeeded.

## Consequences

Large searches skip repeated attempts to build a bounded ID list. A newly proposed item can skip the overlap perimeter when no candidate exists. MySQL still needs enough headroom for concurrent full-text work, statement preparation and server caches. Database service tuning belongs to the operator.

## Links

- [Bound live MySQL keyword ranking](0010-bound-mysql-keyword-candidates.md)
- [Read the vault from one MySQL snapshot](0014-repeatable-read-vault-snapshots.md)
- [Implementation pull request](https://github.com/qiick-io/instituta-core/pull/706)
