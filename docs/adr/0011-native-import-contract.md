# ADR 0011: Native document imports over MCP

- Status: Accepted
- Date: 2026-12-15
- [Implementation pull request](https://github.com/qiick-io/instituta-core/pulls?q=is%3Apr+head%3ALucaGiardi20%2Ffeat-first-mcp-import)

## Context

The first automated native import needed visible publication decisions, portable paths, bounded review for multiple documents, explicit authority, and predictable retrieval after publication.

## Decision

- Record the routing reason under the same policy lock used to choose direct publication or review. Return that reason with the outcome.
- Fold native create paths to lowercase before checking any access or collision rules. Preserve the display title as submitted.
- Submit at most 10 native creates in one transaction. If any create requires review, group all under one review entry. Apply or reject the batch together using each document's perimeter and live publication checks.
- Allow authorized publishers to classify each new native document. Default to an untrusted note. Keep the existing human-controlled source trust ceiling in the effective trust calculation and check publish access when authoritative content changes.
- Report keyword readiness at publication and semantic indexing as asynchronous. Keep session pinning and accept `query` alongside `q`. Generate summaries from descriptive prose and preserve inline code text in indexed snippets.

## Alternatives considered

Preserving original path case would require an additional portable identity across collations, tombstones and erasure digests. One review entry per file would make decisions repetitive and permit partial imports. Giving a publisher key control of the source trust ceiling would remove the existing human approval boundary.

## Consequences

Clients use the returned canonical path, inspect the outcome and select a fresh keyword read for immediate verification. Human reviewers see the complete batch only within the perimeter of every document. The source trust ceiling continues to apply to historical revisions.
