# Bind Git secrets and native batch attribution to their organisation

Status Accepted

Date 2026-12-16

[Implementation pull request](https://github.com/qiick-io/instituta-core/pull/689)

## Context

Before the 1.0 schema freeze, Git still used a separate credential table and stored push verifiers on sources. Native proposal batches accepted principal IDs from a different organisation. Connector schema tests exercised future storage shapes without requiring the runtime fixture of every runnable source provider.

## Decision

Use the reserved connection and channel tables. Authenticate Git tokens, usernames and push verifiers against their organisation, row, table and field using Laravel's application encryption key ring. Git token and username envelopes also bind the remote host. Keep the existing credential workflow and organise writes in the established organisation, source and dependent-row lock order. Revocation pauses bound sources and hides their indexed content until a successful sync after reconnect.

Qualify batch authors with the batch organisation. Credential revocation expires drafts and open batches tied to the revoked key. Unfinished batches also expire when their key row disappears. Actor erasure expires that actor's unfinished batches and removes their attribution. Removing or erasing a source explicitly purges its child proposals and batches in dependency order. A batch groups the source's writes and carries replay and author identifiers whose purpose ends with the source. Standalone proposal decisions and independent audit records follow their existing retention rules.

Run schema fixtures and the runtime fixtures for every registered source provider on SQLite, MySQL and PostgreSQL. Fixture execution may not change the schema.

## Alternatives considered

Keeping the legacy tables through the freeze would preserve two credential stores. Cascading a principal FK would delete batch history, while an unqualified principal FK cannot enforce tenant ownership. Relying on automatic source cascades would bypass explicit proposal and erasure handling.

## Consequences

Earlier beta databases require the [documented reset](../upgrade.md#recreate-an-earlier-beta-database). Operators recreate credentials and signed routes. A principal row can be physically removed after clearing its batch references. Providers added after 1.0 must demonstrate their runtime paths with the existing schema, including the protocol and lifecycle cases applicable to that provider.
