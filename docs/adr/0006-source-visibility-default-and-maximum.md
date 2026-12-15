# 0006 Source visibility is default and maximum

## Status

Accepted

## Date

2026-12-14

## Context

Items inside a source could otherwise be widened beyond the audience the source owner intended, especially when files are edited or moved.

## Decision

Source visibility is both the default and the maximum for every item of that source. Files may only narrow visibility from the source default; they cannot widen it beyond the source maximum. The source setting is the ceiling.

## Alternatives considered

- Per-file visibility with no source ceiling: rejected; accidental exposure when files move or are bulk-edited.
- Source visibility as default only: rejected; a later edit could still widen past the intended audience.

## Consequences

UI copy explains Public / Internal / Restricted against this ceiling. Indexed items enforce the same rule as the live store.

## Links

- UI explanation: [instituta-core#651](https://github.com/qiick-io/instituta-core/pull/651)
- Enforcement: [instituta-core#654](https://github.com/qiick-io/instituta-core/pull/654)
- Related: [0004 Source management](0004-ai-first-source-management-over-mcp.md)
