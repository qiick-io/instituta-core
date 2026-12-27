### Fixed

- **Approved rule exports.** Source sync skips managed exports and indexes surrounding text. Repository proposals preserve managed blocks and marker lines while editing the surrounding document. Sync recognises merged whole-file edits with frontmatter changes (#350).
- **Export diagnostics.** The agent gets a count of the topics where a decision or mirror displaced an otherwise exportable rule.
