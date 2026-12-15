# 0002 MCP OAuth stays Laravel-native

## Status

Accepted

## Date

2026-11-20

## Context

Remote MCP clients expect OAuth 2.1 with PKCE, protected resource metadata and dynamic client registration. Instituta already exposes MCP tools over HTTP. A central token issuer would force every self-hosted install to run a second service.

## Decision

Instituta is its own OAuth authorization server for `/mcp`, using Passport and `laravel/mcp` as shipped (Option A). Consent narrows the grant to the caller's areas and the same resource scopes API keys use. Sign-in for people stays the app's normal login (and optional OIDC); Passport does not replace that. Shared MCP OAuth code lives in `qiick/laravel-mcp-oauth` rather than being copied.

## Alternatives considered

- Central MCP authorization server only: rejected for single-product self-hosted installs.
- API keys alone for MCP: rejected; major remote connectors require OAuth.

## Consequences

Install and upgrade must provision Passport keys before OAuth can be enabled. MCP and REST share one entitlement model. When an operator points protected resource metadata at Signaculum later, tools still see the same scopes.

## Links

- Package: [qiick-io/laravel-mcp-oauth](https://github.com/qiick-io/laravel-mcp-oauth)
- Related: [0003 Write authorization](0003-api-mcp-write-authorization.md)
- Same pattern: [excubia-app 0004](https://github.com/qiick-io/excubia-app/blob/develop/docs/adr/0004-mcp-oauth-laravel-native.md), [externa-core 0001](https://github.com/qiick-io/externa-core/blob/develop/docs/adr/0001-mcp-oauth-laravel-native.md)
