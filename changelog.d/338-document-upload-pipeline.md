### Added

- **Text uploads, server side.** A signed-in person can send a Markdown or text file with up to 64 KB of text to the scope's native source. Only the text is kept, as an Evidence only native document whose headings become sections, through the same screening, publishing rule and review as other native changes. A file can replace an Evidence only native document. A retried file returns its first proposal instead of opening a second, and a file is refused when the scope changed after the page showed it. PDF and Office files are refused with a hint to let the connected AI save their text, and unreadable or too long files with a reason. The uploaded file is deleted in every case (#338). See [ADR 0030](docs/adr/0030-document-uploads-in-the-native-store.md).

### Upgrade notes

- A migration adds the nullable columns `proposals.ingest_metadata` and `connector_deliveries.proposal_id`. It changes no existing row.
