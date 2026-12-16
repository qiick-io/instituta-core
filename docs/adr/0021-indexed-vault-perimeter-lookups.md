# Use indexed perimeter lookups for scoped vault reads

Status Accepted

Date 2026-12-16

[Implementation pull request](https://github.com/qiick-io/instituta-core/pull/699)

## Context

MySQL materialized every product membership in an organisation before checking even one pinned revision. A historical read could build the same memberships again to check the current item. On wider reads, rolling the grant joins into a semijoin could also multiply intermediate rows.

## Decision

For MySQL company- and product-scoped vault reads, use a mergeable product membership query and a scalar proof on the indexed record key and organisation. Check a product row's effective scope before running the proof. Evaluate inherited rows with the existing grant evaluator. Apply the same proof to the current item when the vault read requires current access.

Keep the existing set plan for organisation-wide reads and callers that explicitly materialize keys. Membership predicates are shared with the persistent view. The vault lookup runs in the reader's existing database snapshot and uses no persistent authorization cache. [ADR 0014](0014-repeatable-read-vault-snapshots.md)

## Alternatives considered

Replacing the membership union alone made individual lookups faster but allowed MySQL to multiply rows while joining a wider grant result. Materializing the full eligible key set before a point read preserved the organisation-wide cost. The existing indexes already support the record lookup.

## Consequences

MySQL can look up a point read by record key before expanding product memberships. A broader product read still checks each candidate. The existing evaluator applies credential ceilings and current grants. The read continues to check source sharing, withdrawal, consent and the applicable historical and current access conditions.
