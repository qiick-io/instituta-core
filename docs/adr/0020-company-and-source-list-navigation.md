# 0020 Company and source list navigation

## Status

Accepted

## Date

2026-12-16

## Context

Clients previously opened the editor, and the own company opened through a header shortcut. Sources had no scoped contents list.

## Decision

Put the own company first in Clients and open each company’s products from its row. Open the source contents list from each source row. Keep client and source editing in the row actions menu, and use breadcrumbs to return to the parent list.

## Alternatives considered

Keep the own company in the header or put source contents in the editor. Both hide child records behind a different entry point from the other lists.

## Consequences

The products editor stays the leaf action. Source queries restrict both the source and its items to the current perimeter before returning results.

## Links

- [Fleet decision and implementation](https://github.com/qiick-io/app-ui/pull/473)
- [Product implementation](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3Afix%2Flist-page-row-navigation)
