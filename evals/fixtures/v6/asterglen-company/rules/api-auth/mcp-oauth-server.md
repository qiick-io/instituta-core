---
title: Run the MCP OAuth server inside each product
type: rule
area: api-auth
severity: must
visibility: internal
eval_canary: marbleibis
---

# Run the MCP OAuth server inside each product

Each product that exposes MCP is its own OAuth authorization server. Use the shared MCP OAuth package, ship it disabled, and show the consent page in the product. Do not proxy authorization to another product.

Record marker marbleibis.
