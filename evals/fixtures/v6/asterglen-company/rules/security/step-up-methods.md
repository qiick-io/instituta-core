---
title: Enforce action-specific confirmation methods
type: rule
area: security
severity: must
visibility: internal
eval_canary: amberfinch
---

# Enforce action-specific confirmation methods

Confirm passkey removal, email changes and account deletion with a passkey, or a password plus an authenticator code. For every sensitive or destructive action, require a fresh identity confirmation bound to that action. A password-only account may use its password for its own email.

Record marker amberfinch.
