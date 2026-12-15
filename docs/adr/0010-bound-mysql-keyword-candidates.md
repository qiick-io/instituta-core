# Bound live MySQL keyword ranking

Date 2026-12-15

[Implementation pull request](https://github.com/qiick-io/instituta-core/pull/666)

## Context

Natural-language MCP requests can probe dozens of prefixes and phrases. Evaluating each probe across the complete authorized MySQL corpus exhausted the database statement budget. Distinct scopes and path grants also make a single tenant-wide document frequency unsafe for ranking.

## Decision

Build a compact InnoDB full-text projection of section words and restrict the final shortlist with the existing authorized-item relation. Collect sections that cover all query words across every length band first. Fill the remaining slots with partial matches. Use section length and identity for deterministic ordering within each tier. Recompute final coverage, proximity, length and governing policy preferences inside the shortlist.

Keep index-time word document frequencies per item. Use them when every section from an authorized item is shortlisted. Count partial groups and phrase frequencies within the same shortlist. An MCP eval compares the response before and after enough hidden sections are added to fill the shortlist.

## Alternatives considered

MySQL's native relevance changes when hidden rows are added to a full-text index. Using that score to shortlist would let those rows affect visible results. Materializing exact frequencies for every possible combination of mutable grants and paths would require maintaining a separate corpus for each request perimeter.

## Consequences

The additive migration creates derived tables without rebuilding the live sections table. The upgrade command activates the index after a resumable backfill and preserves a ready projection at the current schema and lexer version. A format change starts a fresh backfill.

The bounded document set can change inverse document frequencies even when fewer than 200 sections match. If 200 shorter sections already cover every query word, they can fill the shortlist ahead of a longer section that final scoring would rank higher. The MySQL eval compares retrieval quality against the full eligible corpus on v1–v4. Search within an existing write transaction uses the compatible path to read uncommitted changes.
