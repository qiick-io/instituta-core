# 0018. Adopt shared Passkeys security section

- Status: accepted
- Date: 2026-12-16
- Deciders: the maintainer
- Links: [app-ui ADR 0015](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0015-manage-passkeys-security-section.md), app-ui PR (manage-passkeys registry)

## Context

Instituta’s Account → Security Passkeys section used a card empty state that repeated the section description and a Register/Cancel form. Excubia and Signaculum already used a one-line empty state and an always-visible name + Add passkey row. app-ui now ships `@qiick/manage-passkeys` as that shared layout.

## Decision

Install and render `@qiick/manage-passkeys` from a thin Fortify wiring wrapper (`resources/js/components/manage-passkeys.tsx`). Keep invitation passkey enrollment on its existing page. Do not change WebAuthn options, user verification or step-up.

## Alternatives rejected

- Keep the Instituta card empty state: violates fleet UI identity.
- Put Fortify hooks in the registry item: rejected in app-ui ADR 0015.

## Consequences

`managePasskeys.*` locale keys are required. Listing `manage-passkeys` under `requiredItems` follows the app-ui registry pin bump that includes the item. Invitation `passkey-register` remains product-local until a shared enrollment control exists.
