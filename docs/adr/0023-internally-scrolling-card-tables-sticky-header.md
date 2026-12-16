# 0023. Internally scrolling card tables keep a sticky header

- Status: Accepted
- Date: 2026-12-16
- Deciders: the maintainer

## Context

Dashboard overview cards wrapped Areas, Sources, Proposals, Activity and Health tables in a bare `max-h-64 overflow-auto` region. Headers scrolled away with the body. The fleet rule in app-ui requires one scroll owner with a sticky header.

## Decision

Use `CardTableScroll` inside `DashboardCard`, labelled with the card title, so each overflowing table keeps a pinned `thead`.

## Alternatives rejected

- Sticky classes on the ad-hoc region only: duplicates the shared component and skips scroll-region a11y.

## Consequences

Dashboard card tables match Excuba/Externa/app-ui. Drop the local copy when Instituta installs `@qiick/card-table-scroll` from a pin that includes the `label` prop.

## Links

- PR: https://github.com/qiick-io/instituta-core/pull/702
- Fleet ADR: https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0022-internally-scrolling-tables-sticky-header.md
