# ADR 0012: Native document imports over MCP

- Status: Accepted
- Date: 2026-12-15
- [Implementation pull request](https://github.com/qiick-io/instituta-core/pull/670)

## Context

The first automated native import needed visible publication decisions, portable paths, bounded review for multiple documents, explicit authority, and predictable retrieval after publication.

## Decision

- Record the routing reason under the same policy lock used to choose direct publication or review. Return that reason with the outcome.
- Fold native create paths to lowercase before checking any access or collision rules. Preserve the display title as submitted.
- Submit at most 10 native creates in one transaction. If any create requires review, group all under one review entry. Apply or reject the batch together using each document's perimeter and live publication checks. An optional HTTP `Idempotency-Key` binds ordered batch content to the credential in the same transaction. Replays use current authorization and proposal status. Acquire the publication mutex before reads fix the batch transaction's snapshot.
- Allow authorized publishers to classify each new native document. Default to an untrusted note. Keep the existing human-controlled source trust ceiling in the effective trust calculation and check publish access when authoritative content changes.
- Report keyword readiness at publication and semantic indexing as asynchronous. Keep session pinning and accept `query` alongside `q`. Generate summaries from descriptive prose in paragraphs, lists and blockquotes. Use the title when there is no descriptive prose and preserve inline code text in indexed snippets.

## Alternatives considered

Preserving original path case would require an additional portable identity across collations, tombstones and erasure digests. One review entry per file would make decisions repetitive and permit partial imports. Giving a publisher key control of the source trust ceiling would remove the existing human approval boundary.

## Consequences

Clients use the returned canonical path, inspect the outcome and select a fresh keyword read for immediate verification. Human reviewers see the complete batch only within the perimeter of every document. The source trust ceiling continues to apply to historical revisions.

## Amendment dated 2026-12-16

[MCP write consistency pull request](https://github.com/qiick-io/instituta-core/pull/701)

Database-backed response preparation and the keyword index commit with the proposal. Embedding dispatch happens after commit and reports failures through Laravel's exception handler while the publication stays successful. Rollback removes the proposal and its index if the response cannot be prepared.

A single native create returns the existing proposal for the same credential, destination, title, area, classification and Markdown while the draft is open or its create revision is current. The retry rechecks live authorisation and erasure rules. Batch replay continues to use the request's `Idempotency-Key`.

Preparing the summary after commit could return an error for a stored document. Ignoring every path conflict could let a caller mistake someone else's document or a revised document for its own submission. Matching the original draft or current create revision preserves that distinction using existing records.

Laravel reports a sanitized diagnostic for database exceptions, including failures from work deferred until after commit. Source sync requires the call audit before dispatch, so the caller can retry an audit failure without requeuing a sync. The atomic response and content-based replay apply to MCP. REST and web proposal responses remain outside this amendment.
