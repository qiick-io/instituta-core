# 0009 Rank governing context before evidence

## Status

Accepted. [0028](0028-rank-rules-on-their-own-in-context.md) changes how rules qualify.

## Date

2026-12-15

## Context

Unrelated rule summaries could fill the context budget before the pack reached a relevant section. Rules declared in parent sources through the `product` field lacked the budget priority of rules stored in product sources. Some Markdown lifecycle declarations appeared as active policy, and a high-scoring audit could lead the pack.

## Decision

Select whole-note rules whose best governing section has a positive relevance score and reaches half the strongest hit. Rank eligible rules by severity, then relevance, then product scope on ties. Use raw keyword scores for keyword retrieval and scores normalized within each search leg for hybrid retrieval. Rank sections by authority before allocating their budget.

Include every selected `must` statement, even when it displaces sections or pushes the pack above budget. Reserve room for the first section when allocating the budget to other rules and resolved summaries. List each rule deferred for budget under `omitted` with its item ID. At sync, report unknown product selectors and normalize note-level supersession declarations into the existing lifecycle metadata.

## Alternatives considered

- Including every applicable rule after the first section would still fill the rest of the pack with unrelated rules.
- Assigning product memberships from a note field would change its read perimeter. Product priority can use the existing selector and policy metadata.
- A new lifecycle table would duplicate state already stored with indexed items and their revisions.

## Consequences

The next source sync indexes the Markdown declarations and surfaces product warnings. Previously published snapshots retain the metadata recorded at publication. The public context-ranking eval exercises budget pressure, frontmatter product rules, supersession, and governing order.

The rule list covers the query’s relevant policy. Applicable rules without a sufficiently relevant hit remain available through other authorised reads. The budget omission list covers relevant rules that passed the relevance filter.

## Links

- [Implementation pull request](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3Afix%2Fcontext-pack-ranking)
- [0001 Rank current sections in brain retrieval](0001-rank-current-sections.md)
