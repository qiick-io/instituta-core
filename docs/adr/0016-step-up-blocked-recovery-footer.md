# 0016 Step-up blocked recovery footer

## Status

Accepted

## Date

2026-12-16

## Context

Connecting an MCP app with step-up required and no eligible confirmation method showed a red error and a body text link to manage passkeys and 2FA, with only Cancel in the footer.

## Decision

Adopt the shared `@qiick/step-up-dialog` blocked recovery: warning-toned body copy and a primary footer button (`recoveryHref` to Account → Security, default label **Set up passkey or 2FA**). Security behaviour (methods, freshness) is unchanged. The account security page has no return URL today, so the user restarts the connection after enrolling a factor.

## Alternatives rejected

- Keep a body text link with stronger styling: still fails the modal footer pattern.
- Add a return URL to Security in this change: out of scope; no existing support on that route.

## Consequences

Products re-pulling the registry item must pass `recoveryHref` instead of a `recovery` ReactNode. Fleet rule: app-ui ADR 0013 and UI rule 17.

## Links

- app-ui: `docs/adr/0013-modal-required-actions-as-footer-buttons.md`
- Call site: `resources/js/pages/oauth/authorize.tsx`
