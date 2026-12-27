### Fixed

- **Groups.** Bulk actions take the public UUID of each group. A malformed ID list is a validation error before identity confirmation. The instance super-admin group cannot be selected for delete, and a bulk action that includes it says why.
- **Tables.** The select column stays beside the name while a wide table scrolls.
