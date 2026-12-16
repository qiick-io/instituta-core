# 0018 Step-up blocked recovery footer

## Status

Accepted

## Date

2026-12-16

## Context

Connecting an MCP app with step-up required and no eligible confirmation method showed a red error and a body text link to manage passkeys and 2FA, with only Cancel in the footer.

## Decision

Adopt the shared `@qiick/step-up-dialog` blocked recovery: warning-toned body copy and a primary footer button (`recoveryHref` to Account → Security, default label **Set up passkey or 2FA**). Use this footer for OAuth consent, connected-app oversight, and admin session revocation. Focus Cancel when the dialog opens and restore focus when it closes. In the confirmation prompt for Security, accounts without a usable local credential can sign out and use the existing email-based password reset. The Security route and enrollment actions keep their confirmation guards. The account security page has no return URL today, so the user restarts the connection after enrolling a factor.

## Alternatives rejected

- Keep a body text link with stronger styling: still fails the modal footer pattern.
- Add a return URL to Security in this change: out of scope; no existing support on that route.

## Consequences

Products re-pulling the registry item must pass `recoveryHref` instead of a `recovery` ReactNode. Fleet rule: app-ui ADR 0015 and UI rule 17.

## Links

- Implementation: [Instituta #690](https://github.com/qiick-io/instituta-core/pull/690)
- [App UI ADR 0015](https://github.com/qiick-io/app-ui/pull/469)
- Call site: `resources/js/pages/oauth/authorize.tsx`
