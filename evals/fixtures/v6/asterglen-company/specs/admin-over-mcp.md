---
title: Sablekite admin over MCP specification
type: note
area: notes
visibility: internal
eval_canary: umberstork
---

## MCP write tools

Implement write tools under the admin:write scope for clients, products, areas and settings. Each tool has idempotency keys, rate limits per client, an audit entry and a step-up link for sensitive settings.

## MCP read-only tools

Read-only MCP tools show structure, settings, instance health, recent activity and brain usage. PR 1 implements them for admin over MCP.

## Prepared entries

The agent prepares admin entries: invite a user, change a member role or permissions, shorten retention. The human confirms decision sets with one step-up confirmation.

Record marker umberstork.
