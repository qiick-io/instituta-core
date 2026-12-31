### Fixed

- **Concurrent upgrades on one storage tree.** A second `instituta:upgrade` in the same release `storage/` tree now stops immediately instead of running migrations alongside another command on that host. It does not coordinate across another machine, Laravel Cloud command, or second environment that uses a different storage root against the same database; run at most one upgrade per database at a time through the deploy pipeline.
