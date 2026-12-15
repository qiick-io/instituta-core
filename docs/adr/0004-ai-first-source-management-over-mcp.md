# 0004 AI-first source management over MCP

## Status

Accepted

## Date

2026-12-08

## Context

Operators and agents need to connect and tune sources without leaving the MCP session for every read. Secrets and trust changes must not become invisible machine side effects.

## Decision

MCP tools manage sources with the scopes `sources:read` and `sources:write`, intersected live with the role of the key's creator. Secrets (tokens, passwords, keys) never pass through MCP; new connections and free-text secret fields are finished by a person through UI links. Raising a source's trust and the personal-data opt-in are only pending requests over MCP; a human confirms them with step-up. Lowering trust applies directly. Every source-management call is audited.

## Alternatives considered

- Pass secrets through MCP tool arguments: rejected; transcripts and logs would retain them.
- Apply Authoritative trust raises immediately from MCP: rejected; that elevation needs human intent ([typed name in step-up](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0009-step-up-confirmation-standard.md)).

## Consequences

Agents can inventory and propose source changes inside their grant. Sensitive elevations stay human-gated. Shipped in [instituta-core#587](https://github.com/qiick-io/instituta-core/pull/587).

## Links

- Implementation: [instituta-core#587](https://github.com/qiick-io/instituta-core/pull/587)
- Related: [0003 Write authorization](0003-api-mcp-write-authorization.md)
- Related: [0006 Source visibility](0006-source-visibility-default-and-maximum.md)
