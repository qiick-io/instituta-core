# Validate MCP tool output schemas

Status Accepted

Date 2026-12-16

[Implementation pull request](https://github.com/qiick-io/instituta-core/pull/692)

## Context

Strict MCP clients rejected context packs containing ordinary notes. The schema listed `null` as a type for `policy_scope`, but its enumeration admitted only `fleet` and `product`. JSON Schema applies both constraints to the same value.

## Decision

Publish `fleet`, `product` and `null` for context sections, resolved entries, omitted entries and search hits. Context rules always have a policy scope. Keep the existing read and resource payloads. Validate successful structured responses from every HTTP tool against the schema returned by MCP discovery. [MCP Tools, Output Schema](https://modelcontextprotocol.io/specification/2026-07-28/server/tools#output-schema) · [JSON Schema Validation §6.1](https://json-schema.org/draft/2020-12/json-schema-validation#section-6.1)

## Alternatives considered

Removing the enumeration would also admit unknown scope strings. Omitting `policy_scope` for ordinary notes would change the existing payload and require clients to interpret a missing property.

## Consequences

Strict clients can validate ordinary notes and scoped policies in the same response. The contract test exercises the JSON sent over HTTP and fails if a declared value excludes a real result. The resolved-product resource continues to return JSON through MCP resource content. [MCP Resources, Reading Resources](https://modelcontextprotocol.io/specification/2026-07-28/server/resources#reading-resources)
