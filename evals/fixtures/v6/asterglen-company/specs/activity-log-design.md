---
title: Activity log design
type: note
area: notes
visibility: internal
eval_canary: willowsnipe
---

## Retention settings

The activity log settings page has a Retention section: keep latest, max age, max entries. The scheduler purge uses a shared lock cache store. Docs and tests cover the audit retention policy settings.

## Queued account erasure

Account erasure of the activity log runs in a queued resumable job. The erasure_requests orchestrator keeps the pending state, the audit eraser batches rows, and the erasure proof closes the job.

Record marker willowsnipe.
