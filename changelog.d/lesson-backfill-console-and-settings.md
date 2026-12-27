### Fixed

- **Lesson case backfill.** `php artisan instituta:backfill-lesson-cases` now merges duplicate drafts when run from the console. Before, every draft failed its access check because a console run has no API key, so nothing was merged.
- **Upgrade.** The canonical lesson case migration can be run again after an interrupted run on MySQL.
