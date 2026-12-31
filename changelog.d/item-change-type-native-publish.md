### Fixed

- **Change feed.** Native publications (reviewed lessons, native rules and decisions, task records) now copy item `type` onto `item_changes`, and an idempotent migration backfills rows that were stored with a null type.
