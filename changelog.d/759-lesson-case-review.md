### Changed

- **Agent lessons.** Exact duplicate submissions collect separate task cases and their evidence on one draft. The review queue starts with more useful cases, caps each operator’s score contribution and gives older drafts a turn. Filter and select up to 100 lessons for one human confirmation.

### Upgrade notes

- Take a database snapshot, run the normal upgrade and run `php artisan instituta:backfill-lesson-cases` in resumable batches. Refresh pending lesson review previews after upgrading.
