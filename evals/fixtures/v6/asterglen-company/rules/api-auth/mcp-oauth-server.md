---
title: Run the MCP OAuth server inside each product
type: rule
area: api-auth
severity: must
visibility: internal
eval_canary: marbleibis
---

# Run the MCP OAuth server inside each product

Each product issues its own MCP OAuth tokens and shows its own consent page. Do not proxy authorization to another product.

Record marker marbleibis.
