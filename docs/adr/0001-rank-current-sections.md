# Rank current sections in brain retrieval

Date 2026-12-14

[Implementation pull request](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3Afix%2Fretrieval-ranking-short)

## Context

Full questions can match common words in long manuals and inventories. Raw hit counts made those sections outrank compact operating rules and fill the context budget. Search scores must also stay independent of documents outside the caller's access perimeter.

## Decision

Rank sections inside the existing source, product and area grants. Parse keyword terms as literal prefixes and score distinct query coverage, rarity and nearby terms alongside heading matches and body length. Compute inverse document frequency inside the authorized scope. SQLite uses a temporary FTS5 index of authorized matches for BM25. Keep source trust separate from a section's rule authority. Record supersession and canonical mirror relationships in existing note frontmatter so the same metadata remains available to live and pinned reads. Keep one citation for equivalent sections after access checks. Reserve room for the first compact hit. Cap section text, and defer lower-scoring material to exact reads once the packet has enough useful content.

## Alternatives considered

- Corpus-wide relevance statistics would let documents outside a caller's scope influence ranking.
- Rewriting the corpus would leave ranking sensitive to new lengthy references.
- A separate section lifecycle table would require deployment and backfill work for metadata already available in live items and vault revisions.

## Consequences

The change requires no migration or reindexing. Existing explicit citations remain usable subject to the same access checks. Section authority and lifecycle are returned by indexed search, context and read. The separate synthetic retrieval eval measures first-result quality and context token cost against the original implementation.
