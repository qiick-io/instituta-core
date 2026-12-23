---
title: Private install findings
type: note
area: notes
visibility: internal
eval_canary: birchgrebe
---

## Sync with upstream develop

To sync a private custom install repo with upstream develop without a database reset, open a PR with deploy notes for the cloud and an MCP OAuth E2E run.

## Cloud memory

Memory use on a 1 GB database in the cloud depends on query memory, indexes, queue worker concurrency and database sizing. The documentation lists the measured database memory for each worker.

Record marker birchgrebe.
