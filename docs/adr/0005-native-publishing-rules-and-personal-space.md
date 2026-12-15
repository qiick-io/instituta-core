# 0005 Native publishing rules and personal space

## Status

Accepted

## Date

2026-12-09

## Context

Native notes need publishing rules that stay inside the caller's perimeter, redact secrets safely, and allow a personal space without weakening organisation opt-in for personal data.

## Decision

An owner chooses one publishing rule per organisation, company or product; child scopes inherit until an owner sets their own. Direct publishing is the default for a single-member organisation; when a second member joins, an owner chooses and the product suggests direct publishing for members with `publish` and review for others. Always-review requires `review` and may use four-eyes. Agents and keys stay within their creator's permissions and perimeter. Native notes in a single owner's personal space may hold email addresses and phone numbers without source opt-in; other spaces retain opt-in. Native Markdown capture replaces safely delimited secrets with `[REDACTED]` before storage and reports the redaction; refuse when safe redaction cannot be established. Appends to existing notes do not require a caller base hash; rewrites keep stale-base checks. Near-duplicate creates become append or update proposals on the existing note.

## Alternatives considered

- Blanket refusal of any native write that looks secret-like: superseded by safe redaction with refuse-when-unsure.
- Letting keys publish outside the creator's perimeter: rejected; isolation would fail silently.

## Consequences

Secret screening, revision history, undo and audit apply in every publishing mode. Batch publishes count as one write against the per-minute key limit while retaining entry caps. Published notes are keyword-searchable on the next live call.

## Links

- Native publish work: [instituta-core#648](https://github.com/qiick-io/instituta-core/pull/648)
- Related: [0003 Write authorization](0003-api-mcp-write-authorization.md)
- Related: [0001 Retrieval ranking](0001-rank-current-sections.md)
