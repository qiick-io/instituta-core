# 0029 Carry open proposals to the replacing grant

## Status

Accepted

## Date

2026-12-25

## Context

An approval of a native proposal or lesson checks the key that proposed it again, so revoking the key of a compromised agent stops everything it left open. Approving a connected app again issues a new grant and revokes the earlier one. The check could not tell this from a revocation: every open proposal of the app failed with `forbidden`, while the review lists still said it could be approved. On 25 December nine confirmed lesson approvals failed this way after the app was connected again to add permissions.

## Decision

- When the same person approves the same app again in the same organisation, the earlier grant records the new one in `replaced_by_api_key_id`. Earlier links move along, so a grant always points at the last one of its line.
- The approval of an open proposal uses the replacing grant when the earlier one ended with the reason `reconsent`. The replacing grant must be active and must itself allow the change: scopes, role, visibility, areas and folders are those of the new consent. The person's current access is checked as before.
- A grant that expired without being revoked is carried over in the same way when the person approves the app again.
- A revocation for any other reason, by a person, an administrator, a security event, the client or token reuse, leaves no link, and removes it when the grant had already been replaced. Revoking the replacing grant stops the proposals of the whole line.
- The link never authenticates a request. The proposal keeps the grant that submitted it as its author.
- The review lists, the proposal page and the approval share one check, which names the key and says whether it was revoked, expired or replaced.
- `instituta:upgrade` adds the links of earlier replacements. The replacing grant is the first one issued in the line after the revoked grant and before its revocation.

## Alternatives considered

- Depending only on the current access of the person who issued the key. Revoking a compromised agent would no longer stop its proposals.
- Moving the open proposals to the new grant. It rewrites who proposed them, and the audit trail would no longer match.
- Keeping one grant row across approvals. Tokens, bindings and the reuse detection of `qiick/laravel-mcp-oauth` depend on a new grant for each consent.

## Consequences

Connecting an app again no longer discards its open proposals. To discard them, revoke the connection. A replaced grant is kept past the 90-day retention while an open proposal still needs it. An app that registers itself as a new client starts a line of its own, so its earlier proposals follow the state of the earlier connection.

## Links

- [Threat model](../threat-model.md)
- [ADR 0002](0002-mcp-oauth-laravel-native.md)
- [ADR 0003](0003-api-mcp-write-authorization.md)
