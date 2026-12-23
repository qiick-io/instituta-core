---
title: Limit Sablekite admin over MCP to reversible changes
type: rule
area: api-auth
severity: must
product: sablekite
resolution_key: api-auth.security-tools
visibility: internal
eval_canary: driftlark
---

# Limit Sablekite admin over MCP to reversible changes

A credential with the admin scope may create and rename clients, products and areas and change ordinary settings. An agent may only prepare invitations, role changes and shorter retention. A person confirms them through the step-up link.

Record marker driftlark.
