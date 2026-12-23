# 0027 Confirmed admin changes over MCP

## Status

Accepted

## Date

2026-12-23

## Context

An owner's agent can make small changes that can be undone ([0026](0026-reversible-admin-changes-over-mcp.md)). Inviting people, changing roles and shortening the activity log cannot be left to it: the first two give someone access, and the last deletes entries for good. The decision sets of [instituta-core#784](https://github.com/qiick-io/instituta-core/issues/784) already let a person confirm once what an agent prepared.

## Decision

`instituta_admin_prepare` stores one of four kinds of change: `invite_user`, `change_user_roles`, `change_role_permissions` and `shorten_retention`. It uses `admin:write`. Only the person who created the credential can confirm it, on the page and with the step-up of the decision sets.

- **Shorter retention is the single exception** to the rule that irreversible actions stay out of MCP. It needs a super-admin, shows how many entries would go, and stands alone in its set.
- A set has one purpose and one kind. Changes that give access to administration stand alone.
- An entry stores the IDs of its targets and a keyed digest of everything it depends on: roles with their permissions, groups, open invitations, and all three retention values. The same service describes the change for the agent, the page and the confirmation.
- The confirmation compares a locking read with the snapshot of its transaction. If a role or setting changed while it waited, it starts over and then finds the difference.
- Only the confirmation reaches the actions that write. A test fails if another class does.
- The page shows the email address. The agent's answer, the activity log and the export do not. The stored change is encrypted and deleted once the set is confirmed, outdated or expired.

## Alternatives considered

- A second confirmation page for admin changes: rejected, because two pages with the same purpose are two places to get the security wrong.
- Let the agent send the full list of roles: rejected, because it could remove a role by forgetting it.
- Judge the caller's own rights with the usual policies when preparing: not possible, because a credential has no super-admin bypass. Both sides judge the person, and the policies of the web UI run again when the change is applied.
- Send invitation emails inside the transaction: rejected, because a retry would mail links that do not work.

## Consequences

An agent that follows hostile text can put a wrong invitation in front of a person. The page then has to make that visible, so it shows the address, an unknown domain and the resulting permissions. A person who confirms without reading can still give a stranger access.

Deleting accounts or clients, secrets, super-admin, one's own roles, groups and built-in roles stay in the web UI.

## Links

- Implementation: [instituta-core#812](https://github.com/qiick-io/instituta-core/issues/812)
- Related: [0026 Reversible admin changes over MCP](0026-reversible-admin-changes-over-mcp.md)
