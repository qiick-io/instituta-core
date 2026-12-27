### Changed

- **Pinned search.** Search and context pinned with `session` or `as_of` use a new revision word index to skip revisions that cannot match, instead of reading every revision of the snapshot. Results are unchanged.

### Upgrade notes

- Run `php artisan instituta:index-revision-search` once after the upgrade to index existing revisions. It is resumable and runs online. Until it finishes, pinned search scans as before. See [UPGRADING.md](UPGRADING.md#revision-search-index).
