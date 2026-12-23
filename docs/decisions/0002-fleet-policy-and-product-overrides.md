# Apply fleet policy with product overrides

Date 2026-12-15

[Implementation pull request #663](https://github.com/qiick-io/instituta-core/pull/663)

## Context

One policy often governs an entire fleet. A product sometimes needs a more specific rule or decision on the same topic. Agents need to see the applicable policy and understand why an accessible default differs.

## Decision

A rule or decision without a product selector applies to every product within the reader's existing perimeter. A policy scoped to a product applies only to that product. An active, applicable and authoritative product policy takes precedence over a fleet default with the same `resolution_key`. Product-scoped search, context and resolved views put the product policy first and mark the fleet policy as overridden for that product. Unscoped search can show both with their scope labels. [ADR 0028](../adr/0028-rank-rules-on-their-own-in-context.md) applies the override in context when the task names one product.

## Alternatives considered

- Always require a product. Authors would duplicate policy for each product and would need to revisit every fleet policy each time they add a product.
- Supersede the fleet entry globally. That would remove a default that other products still follow.

## Consequences

Authors can maintain one fleet default and record exceptions by reusing its topic key. The policy's original status, trust, citation and access limits still apply. The change uses existing item scope and metadata and requires no migration.
