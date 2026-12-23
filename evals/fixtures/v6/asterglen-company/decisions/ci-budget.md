---
title: Continuous integration budget
type: decision
area: tooling
visibility: internal
eval_canary: slatelinnet
---

## Consequences

Coverage runs once per PR. The mutation workflow runs on a schedule, and its timeout stays under one hour. A red run blocks the merge.

Record marker slatelinnet.
