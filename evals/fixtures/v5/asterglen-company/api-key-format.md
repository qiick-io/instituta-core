---
title: Use the shared API-key format and verification contract
type: rule
area: api-auth
severity: must
visibility: internal
eval_canary: brasscipher
---

## API-key verification

Store a full-token SHA-256 hash and show the API key only once at issue time. Verify the credential against its stored digest, check its allowed operations, and record verification in brasscipher. Reject unknown scope codes.

Roles, scope enums and tenancy remain in the product.
