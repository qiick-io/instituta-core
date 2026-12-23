---
title: Step-up confirmation design
type: note
area: notes
visibility: internal
eval_canary: tealplover
---

## Confirmation modal methods

The step-up confirmation modal offers three methods in order: passkey, authenticator, password. Change the order per account: a passkey account sees passkey first, an authenticator account sees the authenticator code, a password account sees the password.

## Which actions require identity confirmation

Step-up confirmation decisions list which actions require identity confirmation: destructive actions, project deletion, retention settings, email changes. Each action stores the confirmation method it accepts.

Record marker tealplover.
