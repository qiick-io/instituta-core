# Architecture Decision Records

Product-specific decisions for Instituta Core (brain perimeter, visibility, native store, retrieval and MCP). Fleet-wide decisions live once in [`qiick-io/app-ui` `docs/adr/`](https://github.com/qiick-io/app-ui/tree/develop/docs/adr) and are linked from here when useful, not copied.

Format: [MADR-light](https://github.com/adr/madr/blob/main/docs/madr-light/template.md).

## Index

| #    | Title                                             | Date       | Status   |
| ---- | ------------------------------------------------- | ---------- | -------- |
| 0001 | Rank current sections in brain retrieval          | 2026-12-14 | Accepted |
| 0002 | MCP OAuth stays Laravel-native                    | 2026-11-20 | Accepted |
| 0003 | API and MCP write authorization by resource scope | 2026-12-05 | Accepted |
| 0004 | AI-first source management over MCP               | 2026-12-08 | Accepted |
| 0005 | Native publishing rules and personal space        | 2026-12-09 | Accepted |
| 0006 | Source visibility is default and maximum          | 2026-12-14 | Accepted |
| 0007 | Organisation principals and Spatie teams          | 2026-11-22 | Accepted |
| 0008 | Public deterministic retrieval evals in CI        | 2026-12-14 | Accepted |
| 0009 | Rank governing context before evidence            | 2026-12-15 | Accepted |
| 0010 | Bound live MySQL keyword ranking                   | 2026-12-15 | Accepted |
| 0011 | Explicit API key issuance scope                    | 2026-12-15 | Accepted |
| 0012 | Native document imports over MCP                   | 2026-12-15 | Accepted |
| 0013 | Bound source index writes                          | 2026-12-15 | Accepted |
| 0014 | Read the vault from one MySQL snapshot              | 2026-12-16 | Accepted |
| 0015 | Laravel Boost fleet agent tooling standard          | 2026-12-16 | Accepted |
| 0016 | Bind Git secrets and native batch attribution to their organisation | 2026-12-16 | Accepted |
| 0017 | Validate MCP tool output schemas                   | 2026-12-16 | Accepted |
| 0018 | Adopt shared Passkeys security section            | 2026-12-16 | Accepted |
| 0019 | Step-up blocked recovery footer                     | 2026-12-16 | Accepted |
| 0020 | Company and source list navigation                  | 2026-12-16 | Accepted |
| 0021 | Use indexed perimeter lookups for scoped vault reads | 2026-12-16 | Accepted |
| 0022 | Adopt admin UI interaction rules                    | 2026-12-16 | Accepted |
| 0023 | Internally scrolling card tables sticky header      | 2026-12-16 | Accepted |
| 0024 | Bound MySQL perimeter work and recover queue polling | 2026-12-17 | Accepted |
| 0025 | Read administration over MCP                       | 2026-12-23 | Accepted |
| 0026 | Reversible admin changes over MCP                  | 2026-12-23 | Accepted |
| 0027 | Confirmed admin changes over MCP                   | 2026-12-23 | Accepted |
| 0028 | Rank rules on their own in context                  | 2026-12-23 | Accepted |
| 0029 | Carry open proposals to the replacing grant         | 2026-12-25 | Accepted |
| 0030 | Document uploads and notes in the native store      | 2026-12-27 | Accepted |

## Fleet decisions implemented here

- [Auth contract](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0003-auth-contract-oidc-local-authorization.md)
- [OIDC client package](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0004-one-oidc-client-package.md)
- [Fleet core schema](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md)
- [Core hardening and migrations freeze](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0006-core-hardening-and-migrations-freeze.md)
- [Shared packages](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0007-shared-packages-cross-cutting.md)
- [Step-up confirmation](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0009-step-up-confirmation-standard.md)

Sibling product indexes: [externa-core](https://github.com/qiick-io/externa-core/tree/develop/docs/adr), [excubia-app](https://github.com/qiick-io/excubia-app/tree/develop/docs/adr), [signaculum-core](https://github.com/qiick-io/signaculum-core/tree/develop/docs/adr).

## How to add a new ADR

1. Add `NNNN-kebab-title.md` with the next number.
2. Use Status, Date, Context, Decision, Alternatives considered, Consequences, Links.
3. Keep the record to one screen; link fleet ADRs in app-ui instead of restating them.
4. Update this index.
