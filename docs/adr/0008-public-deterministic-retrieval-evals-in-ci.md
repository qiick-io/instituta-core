# 0008 Public deterministic retrieval evals in CI

## Status

Accepted

## Date

2026-12-14

## Context

Retrieval ranking and context packing can regress without a public, repeatable check. Paying hosted model APIs for every CI run would couple quality gates to external spend and flaky providers.

## Decision

Public evals roll out in phases. Phase 1 runs deterministic evals for the Instituta MCP brain in public CI. Phase 2 may add local-model LLM-judge evals without paid API keys. Phase 3 publishes results. Other products adopt the pipeline once Instituta's path is stable.

## Alternatives considered

- Start with paid hosted judges in CI: rejected; cost and non-determinism obscure regressions.
- Wait for every product before any public eval: rejected; Instituta's brain is ready to prove the harness first.

## Consequences

CI gains a fast, deterministic signal for retrieval quality and token cost. Ranking changes ([0001](0001-rank-current-sections.md)) can be measured against the previous implementation.

## Links

- Implementation track: [instituta-core#658](https://github.com/qiick-io/instituta-core/pull/658)
- Related: [0001 Retrieval ranking](0001-rank-current-sections.md)
