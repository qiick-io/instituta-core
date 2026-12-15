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

## Consent and grant lifecycle, 2026-12-15

The rc.3 integration uses browser-bound consent and the shared confirmation dialog. Fortify's factors provide a five-minute, single-use proof bound to the browser session, actor, current credentials, action and target. A password-only confirmation cannot issue that proof. Publishing and deletion each require a separate opt-in, recorded in the existing credential metadata and consent evidence.

Connected apps uses the package's recoverable revocation and preserves the previous 30 days of revoked grants. Full organisation owners and instance super-administrators review grants one organisation at a time and confirm each revocation. Super-administrator grants are protected. Account-wide browser and factor changes revoke independent OAuth credentials. Failed cleanup is reported and retried. Individual browser sign-out still follows the browser-only path. A changed or reset password expires unused confirmation proofs and leaves existing app grants active.

The host-only browser binding uses a Secure cookie. Consent requires an HTTPS issuer, including when TLS terminates at the ingress. Managed Laravel Cloud ingress uses the framework's proxy handling. Self-hosted operators configure the literal addresses of their TLS proxies as described in the [upgrade notes](../upgrade.md#mcp-oauth-100-rc3).

This keeps verification in Fortify and revocation in the package. Building separate OAuth factor storage or a separate grant registry would duplicate account state and introduce another source of truth. The changes require no new database fields.

## Links

- Package: [qiick-io/laravel-mcp-oauth](https://github.com/qiick-io/laravel-mcp-oauth)
- Package decision: [0009 Consent and grant lifecycle protections](https://github.com/qiick-io/laravel-mcp-oauth/blob/v1.0.0-rc.3/docs/adr/0009-consent-and-grant-lifecycle-protections.md)
- Product adoption: [instituta-core#684](https://github.com/qiick-io/instituta-core/pull/684)
- Related: [0003 Write authorization](0003-api-mcp-write-authorization.md)
- Same pattern: [excubia-app 0004](https://github.com/qiick-io/excubia-app/blob/develop/docs/adr/0004-mcp-oauth-laravel-native.md), [externa-core 0001](https://github.com/qiick-io/externa-core/blob/develop/docs/adr/0001-mcp-oauth-laravel-native.md)
