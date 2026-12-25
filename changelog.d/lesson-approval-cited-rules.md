### Changed

- **Lesson approvals.** An approved lesson now needs a new review only when a rule it depends on changes: a rule it cites, one on the same topic, or one in the area of a record it cites. Before, a change to any rule or decision of the product stopped all its lessons, and agents got `none_matched`.

### Upgrade notes

- `php artisan migrate` keeps the lesson approvals that are valid when it runs. Lessons that already ask for a new review still need one: open them in **Review → Proposals**, suspend, then approve and resume.
