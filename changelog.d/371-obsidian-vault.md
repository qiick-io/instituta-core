### Added

- **Obsidian vaults.** A vault works as a source as it is (#371). Embeds, links to headings and blocks, aliases, tags in the text and callouts are read and shown in the reading view. See [Obsidian vaults](docs/FORMAT.md#81-obsidian-vaults).
- **Tags.** `GET /search`, `GET /items` and `instituta_search` take a `tag` filter. Search also finds notes by their aliases and frontmatter tags.
- **Graph.** Edges have `to_section`, the anchor of the section that a link names.

### Changed

- **Sync report.** Obsidian canvas and Bases files are listed as skipped, with the reason.

### Upgrade notes

- The first sync after the upgrade reads every file again. Notes with aliases or tags show up once as changed, and embeddings of their first section are created again.
