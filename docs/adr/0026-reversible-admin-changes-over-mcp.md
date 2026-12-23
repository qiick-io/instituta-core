# 0026 Reversible admin changes over MCP

## Status

Accepted

## Date

2026-12-23

## Context

An owner's agent can read the administration ([0025](0025-read-administration-over-mcp.md)). Adding a client or turning on lesson recall still needed the web UI. The server cannot tell a person's request from an instruction hidden in a document that the agent read, so what a call can do at most is the protection.

## Decision

`admin:write` is a scope of its own for two tools. `instituta_structure_update` creates and renames clients, products and areas. `instituta_settings_update` changes the settings on a fixed list. Both do only what the same person can undo in full.

- They call the actions and policies of the web UI, as the person who created the credential. Super-admin settings use a named check for the listed keys, not the bypass.
- Activity log retention can only grow, because a shorter one deletes entries for good.
- A change names the value it replaces. The change, its activity entry and its retry binding commit together, after the credential, the organisation and the changed rows are locked.
- Slugs and area keys never change on a rename, because notes, key limits and publishing rules refer to them.
- The name of an area is a row in `brain_areas`. Items keep the area as text. Owners manage the names on the Dashboard too, so no function exists only over MCP.

If the web UI starts to ask for identity confirmation for one of these changes, a test fails and the tool must refuse with the link instead.

## Alternatives considered

- Reuse `brain:write` or `admin:read`: rejected, because existing connections would become administrators without anyone choosing it.
- One tool with every admin action: rejected, because a closed list per tool is easier to review and to explain.
- Return every setting as writable and rely on the client's approval prompt: rejected, because clients can approve tools automatically.
- Rename the area in the items: rejected, because it would touch files, key limits and rules, and could not be undone in one step.

## Consequences

Injected text can still cause a small change, such as a rename. It is visible in the activity log and can be undone. Invitations, roles and shorter retention need a person's confirmation and wait for the decision sets of [instituta-core#784](https://github.com/qiick-io/instituta-core/issues/784).

## Links

- Implementation: [instituta-core#796](https://github.com/qiick-io/instituta-core/issues/796)
- Related: [0003 Write authorization](0003-api-mcp-write-authorization.md)
- Related: [0004 Source management over MCP](0004-ai-first-source-management-over-mcp.md)
