# 0007 Organisation principals and Spatie teams

## Status

Accepted

## Date

2026-11-22

## Context

Instituta is multi-tenant. A nullable `principals.organisation_id` would allow instance-level keys that cross organisation boundaries. Spatie teams also had to be enabled before organisation roles existed, or primary keys on the permission pivots would need a rewrite later.

## Decision

Every principal and every API key it owns belongs to exactly one organisation: `principals.organisation_id` is NOT NULL. Spatie Permission teams are on in the `create_` migrations, with `organisation_id` as the team foreign key (not `team_id`). Group tables come from `qiick/laravel-access` package migrations under the standard names. Spatie's own tables stay Spatie's; the access package never edits them.

## Alternatives considered

- Nullable organisation on principals for instance keys: rejected for Instituta; an instance principal needs its own dedicated decision in products that require one.
- Enable Spatie teams after roles already exist: rejected; `permission:setup-teams` rebuilds pivot primary keys.

## Consequences

Conformance expects NOT NULL organisation on principals. Brain access grants and group pivots reference the package group tables. Fleet schema detail lives in [app-ui 0005](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md).

## Links

- Fleet schema: [app-ui 0005](https://github.com/qiick-io/app-ui/blob/develop/docs/adr/0005-fleet-core-schema.md)
- Package: [qiick-io/laravel-access](https://github.com/qiick-io/laravel-access)
