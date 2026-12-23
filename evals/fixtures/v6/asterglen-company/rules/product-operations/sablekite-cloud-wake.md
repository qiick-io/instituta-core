---
title: Wake Sablekite on the hosting cloud every hour
type: rule
area: product-operations
severity: must
product: sablekite
visibility: internal
eval_canary: jadeswift
---

# Wake Sablekite on the hosting cloud every hour

Run one scheduled request per hour so the hibernating database and queue worker start. Do not add an always-on worker.

Record marker jadeswift.
