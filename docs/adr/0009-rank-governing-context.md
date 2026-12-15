# 0009 Rank governing context before evidence

## Status

Accepted

## Date

2026-12-15

## Context

Unrelated rule summaries could fill the context budget before the pack reached a relevant section. Rules declared in parent sources through the `product` field lacked the budget priority of rules stored in product sources. Some Markdown lifecycle declarations appeared as active policy, and a high-scoring audit could lead the pack.

## Decision

Use the first governing search hit per item to select and rank whole-note rules. Give product rules priority for the selected product and reserve space for the first section that fits. Give governing sections priority during section selection. At sync, report unknown product selectors and normalize note-level supersession declarations into the existing lifecycle metadata.

## Alternatives considered

- Including every applicable rule after the first section would still fill the rest of the pack with unrelated rules.
- Assigning product memberships from a note field would change its read perimeter. Product priority can use the existing selector and policy metadata.
- A new lifecycle table would duplicate state already stored with indexed items and their revisions.

## Consequences

The next source sync indexes the Markdown declarations and surfaces product warnings. Previously published snapshots retain the metadata recorded at publication. The public context-ranking eval exercises budget pressure, frontmatter product rules, supersession, and governing order.

## Links

- [Implementation pull request](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3Afix%2Fcontext-pack-ranking)
- [0001 Rank current sections in brain retrieval](0001-rank-current-sections.md)
