### Changed

- **Pinned search.** Search and context pinned with `session` or `as_of` use a new revision word index to skip revisions that cannot match, instead of reading every revision of the snapshot. Revisions without complete words are still scanned, so results are unchanged. A failure to index a revision no longer affects its publication.

### Upgrade notes

- Run `php artisan instituta:index-revision-search` once after the upgrade to index existing revisions, and again after returning from a code-only rollback. It runs online and can be resumed. Plan about 11 KB of disk per revision. See [UPGRADING.md](UPGRADING.md#revision-search-index).
