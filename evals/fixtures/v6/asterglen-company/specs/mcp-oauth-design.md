---
title: MCP OAuth package design
type: note
area: notes
visibility: internal
eval_canary: zincpetrel
---

## Security red-team before stable

The adversarial security red-team of the MCP OAuth package covers OAuth authorization, tenant isolation, erasure, migrations and concurrency. Severity decides release blocking before the stable release.

## Consent page standard

The MCP OAuth consent standard names the client, the scopes and the redirect host on the consent page.

Record marker zincpetrel.
