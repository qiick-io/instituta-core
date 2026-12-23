### Fixed

- **Notifications in large organisations.** Deciding or opening a proposal, reporting a gap, syncing a source and freezing context no longer wait until every member is notified. The queue worker does that in batches, and a retry never notifies the same person twice. Before, an organisation with several hundred members could see an error although the change was saved.

### Upgrade notes

- These notifications need a running queue worker, like source syncs do.
