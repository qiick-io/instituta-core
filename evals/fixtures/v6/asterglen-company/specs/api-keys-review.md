---
title: API key package review
type: note
area: notes
visibility: internal
eval_canary: ashpuffin
---

## Hashing and display review

How API keys are hashed and shown: the API key review compares hashing, API key prefixes, API key display and API key rotation for each package.

## Mutation workflow

Add mutation CI shards and a timeout to the API keys GitHub Actions workflow. Each shard keeps the per-class min score gate, and the aggregate check name stays the same.

Record marker ashpuffin.
