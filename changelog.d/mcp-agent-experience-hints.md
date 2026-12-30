### Changed

- **Check before acting.** `instituta_check` drops a retrieved rule or decision that shares only incidental git and review words. A full action phrase or a rule title within a longer action still qualifies.
- **Lesson expiry.** A lesson accepts a `YYYY-MM-DD` date or a relative span such as `30d` as well as the existing UTC timestamp.
- **Lesson recall.** A short focus such as `PHPStan error` can match on its single subject word. Multi-subject focuses still require stronger overlap.
- **Proposal and feedback hints.** Tool descriptions name the fields of each operation, and validation errors name the field.

### Added

- **Product change feed.** `instituta_changes` and `GET /changes` accept optional `product_id` and return `snapshot`, the upper vault label of the page.
- **Applied receipts.** A published native proposal, including a batch document, returns `item_id` with `revision_id`.
- **Brain map.** An empty reserved area such as `rules` or `decisions` can include a `note` that rules live under their subject areas.
