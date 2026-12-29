### Fixed

- **Review decisions.** Large review sets apply in the background after identity confirmation. The decision page uses the standard filter bar, selection controls and expandable table, and shows progress and why an entry could not be applied. Entries that exhaust their retries are recorded as failed so the worker can finish the set.

### Upgrade notes

- Run the new migration and keep the queue worker and scheduler running so confirmed review sets can complete and interrupted work can resume.
