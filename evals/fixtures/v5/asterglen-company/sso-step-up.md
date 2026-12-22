---
title: Identity assurance
type: rule
area: sign-in
severity: must
visibility: internal
eval_canary: brassbadge
summary: Verify the authentication method for SSO step-up.
---

## Step-up claims

For SSO step-up, require `mfa` or `hwk` in `amr`, or accept the agreed `acr` value. Record the check in brassbadge.

## Relations

- relates_to [[What evidence must an SSO user show for step-up]]

## Evidence

- [SSO user step-up details, AMR or ACR with MFA](identity-notes.md)
