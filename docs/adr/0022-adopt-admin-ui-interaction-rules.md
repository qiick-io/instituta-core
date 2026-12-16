# 0022 Adopt admin UI interaction rules

## Status

Accepted

## Date

2026-12-16

## Context

App-ui [ADR 0021](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0021-align-admin-ui-interactions.md) and PR [#474](https://github.com/qiick-io/app-ui/pull/474) codified the approved admin interaction rules from the Externa UI audit. Instituta already adopted row navigation (#697), themed section actions (#696), slug autofill (#695) and API-key / date-picker fixes (#698). Remaining gaps were URL-backed Connected apps tabs, Users drawer footer copy, flash delivery identity and typed confirmation for permanent bulk Groups deletion.

## Decision

- Use `FormFooterActions` on the Users create/edit drawer with verb + object submit labels (`Create user` / `Save user`).
- Give Connected apps personal and admin tabs their own URLs (`?tab=clients`) so reload, share and back restore the view; Space and Enter activate the Link-backed tabs.
- Announce redirect flash toasts from each Inertia `router.on('flash')` delivery (structured toast and legacy success/error/warning), so two same-copy operations both toast and a remount cannot replay a spent delivery; routine Settings saves keep only the inline Saved signal.
- Require a localized phrase that includes the count for permanent bulk Groups deletion; keep actionable failures inside the open confirmation for retry or cancel.

## Alternatives considered

Leaving local Tabs state and text-based flash dedupe would keep silent second deliveries and broken deep links. One-click permanent bulk deletion would weaken the irreversible-action safeguard already used for single force delete.

## Consequences

Connected apps, Users and Groups trash flows match the fleet pattern pages. Soft-delete confirmations stay name-free. Settings “Save changes” labelling remains a shared registry follow-up outside this PR. Sibling products still need the same remaining gaps where open PRs do not already cover them.

## Links

- [Instituta Core #700](https://github.com/qiick-io/instituta-core/pull/700)
- [App UI #474](https://github.com/qiick-io/app-ui/pull/474)
- [App UI ADR 0021](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0021-align-admin-ui-interactions.md)
- Team Leader item `task_6d14afc64294`
