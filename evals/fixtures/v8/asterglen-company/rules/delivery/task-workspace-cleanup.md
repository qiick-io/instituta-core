---
title: Clean up the task workspace
type: rule
area: delivery
severity: must
visibility: internal
eval_canary: emberplover
---

# Clean up the task workspace

When a task PR is merged or the work is dropped, check for unpushed work, then remove the task worktree and its disposable database. Read the full rule for its other conditions.

Record marker emberplover.
