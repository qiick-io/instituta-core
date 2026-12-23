---
title: Keep required status checks reporting
type: rule
area: tooling
severity: must
visibility: internal
eval_canary: nickelcrane
---

# Keep required status checks reporting

Give each required check one aggregate job with a stable name. A skipped or sharded job must still report to that name.

Record marker nickelcrane.
