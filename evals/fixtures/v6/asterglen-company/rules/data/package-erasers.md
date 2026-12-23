---
title: Let each package erase its own personal data
type: rule
area: data
severity: must
visibility: internal
eval_canary: flintrobin
---

# Let each package erase its own personal data

Every package registers an eraser for the rows it owns. The product orchestrator runs the erasers and stores one proof.

Record marker flintrobin.
