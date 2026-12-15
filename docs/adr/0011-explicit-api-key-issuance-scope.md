# 0011 Explicit API key issuance scope

## Status

Accepted

## Date

2026-12-15

## Context

The header scope selects the part of the Brain a person is browsing. Owners can issue credentials for other scopes they manage from the same API keys page.

## Decision

The API key form selects the organisation, company or product for the key. It starts with the header selection when the creator can issue keys there and leaves the field empty otherwise. Changing the form scope keeps the session scope and refreshes the grantable abilities and areas.

The server requires an explicit scope type and ID, resolves them against the active person's owner grants and validates area limits there. Issuance rechecks the owner grant and checks the requested abilities, including native publish and delete delegation, for the chosen scope. A missing, unknown or unauthorised scope fails closed.

## Alternatives considered

- Use the header scope for every new key. Rejected because browsing and credential issuance have independent purposes.
- Let the client submit any scope visible in the header. Rejected because a readable scope may lack an owner grant or permission to delegate an ability.

## Consequences

An owner can issue keys in another company or product without changing the Brain they are browsing. The keys list and detail drawer show the scope name for verification.

## Links

- [Implementation pull request](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3Afeat%2Fapi-key-scope-selector)
