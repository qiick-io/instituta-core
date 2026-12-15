# 0003 API and MCP write authorization by resource scope

## Status

Accepted

## Date

2026-12-05

## Context

Global environment switches that muted AI or MCP writes duplicated and contradicted per-key resource scopes. Effective access became hard to reason about for operators and for agents.

## Decision

API and MCP write access follows the key's resource write permission and the creator's role. REST and MCP share the same resource and action vocabulary; tools check effective access at discovery and invocation. Human approval, audit and similar gates stay separate where an operation is dangerous. Global write kill switches are not part of the authorization model.

## Alternatives considered

- Keep global write switches as a fleet kill switch: rejected; they duplicate per-key scopes.
- Different write rules for the assistant and for MCP: rejected; one vocabulary covers both.

## Consequences

Operators grant writes through scopes and roles. Source-management tools ([0004](0004-ai-first-source-management-over-mcp.md)) intersect `sources:read` / `sources:write` with the creator's role live. Step-up and publishing rules remain explicit product controls.

## Links

- Resource-scope contract: [app-ui docs/api-keys.md](https://github.com/qiick-io/app-ui/blob/develop/docs/api-keys.md#permission-vocabulary)
- Same decision: [excubia-app 0006](https://github.com/qiick-io/excubia-app/blob/develop/docs/adr/0006-api-mcp-write-authorization.md), [externa-core 0009](https://github.com/qiick-io/externa-core/blob/develop/docs/adr/0009-api-mcp-write-authorization.md)
