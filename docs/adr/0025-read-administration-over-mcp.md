# 0025 Read administration over MCP

## Status

Accepted

## Date

2026-12-23

## Context

People work with Instituta mostly from their own AI agent. For anything in the admin sections they still had to open the web UI, even to look. The fleet rule keeps users, roles and settings out of MCP, and Instituta has an approved exception for its own administration.

## Decision

`admin:read` is a new scope for one read-only tool, `instituta_admin`. Only an owner of the whole organisation, without area or folder limits, can grant it, and every call checks that again. Each view then asks for what its page in the web UI asks for.

Policies based on application permissions refuse API actors, so the views name the permission and check it against the creator's ceiling. For a super-admin that is the list of permissions and never the bypass.

Usage has its own tool, `instituta_stats`, with `brain:read`, because everyone who reads the brain may see how much their part of it is used.

## Alternatives considered

- Reuse `brain:read` or `brain-review:read`: rejected, because existing connections would become able to read the administration without anyone choosing it.
- One tool per section: rejected, because every connected agent pays for each tool description in its context.
- Return email addresses so that an agent can match people: rejected, because IDs and names are enough and an address is useful to an attacker.

## Consequences

Changes over MCP need a separate scope, `admin:write`, and their own review. New views and metrics can be added without breaking clients. A new setting must be classified before it can ship.

## Links

- Implementation: [instituta-core#789](https://github.com/qiick-io/instituta-core/issues/789)
- Related: [0002 MCP OAuth](0002-mcp-oauth-laravel-native.md)
- Related: [0003 Write authorization](0003-api-mcp-write-authorization.md)
- Related: [0004 Source management over MCP](0004-ai-first-source-management-over-mcp.md)
