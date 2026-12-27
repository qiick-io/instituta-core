# 0030 Document uploads and notes in the native store

## Status

Accepted

## Date

2026-12-27

## Context

Instituta 1.0 adds a minimal upload and a note editor in **Sources**. On 27 December the maintainer limited the upload in 1.0 to Markdown and text: a person's own AI reads a PDF or DOCX and saves the text over MCP, and the app's own PDF and DOCX extraction comes after 1.0. The full version will add those formats, OCR, optional originals, large and resumable uploads, re-extraction, connectors such as Google Drive and Notion, and richer editing. The schema is close to its freeze and production holds real data, so the minimal version must not need a schema change or a migration of existing rows to grow into the full one.

## Decision

- **One file, one native item.** An upload becomes a native create (or, for **Replace**, a native update pinned to the revision the person read) in the scope's native source. It goes through `ProposeBrainChangeAction`: the same secret and personal-data screening, publishing rule, review, revision history, undo and audit as every native change. Uploads add no write path of their own. A note written in the editor is the same native proposal without a file.
- **Markdown and text only in 1.0.** `md`, `markdown` and `txt` files in UTF-8. A PDF or Office file is refused with `extract_with_ai`, and the page tells the person to ask their connected AI to read it and save the text. Other types are refused with `unsupported_type`.
- **Only the text is kept.** It is normalised to UTF-8 without a byte order mark and with Unix line ends, and its headings become sections with stable anchors. The uploaded bytes are deleted before the request ends, also on refusal or error. PHP removes any temporary upload left by a crash at the end of the request. Nothing is staged on disk or in a queue.
- **Limits.** 20 MiB per file and 10 files per drop, one request per file, at most 20 requests a minute per person. The stored text is at most the 64 KiB of any native document, so a longer file is refused with `text_too_long`. Binary, invalid or empty text is refused with `unreadable`.
- **Provenance per revision.** A new nullable JSON column, `proposals.ingest_metadata`, carries `format`, `bytes` and `extractor_version` from the upload to publication. The publisher copies it to `item_revisions.metadata.ingest`. Only the upload action sets it, never request input. Revisions without it are notes, agent writes or older documents.
- **File text is data.** It is stored as untrusted Markdown content, so agents receive it as Evidence only with its source and trust label. Only a person with the trust permission can raise it later. Frontmatter in an uploaded file cannot change type or trust, because native documents only take typed fields from the validated proposal. Instituta has no detector for instruction patterns in text: the controls are the trust label, the quoting of evidence and the review rules, not a filter.

## How the full version fits without a schema change

| Later capability | What it uses |
| --- | --- |
| PDF and DOCX extraction | `DocumentTextExtractor` already reads PDF (with page limits) and DOCX locally for Git assets. The upload action calls it, turns PDF pages into `## Page N` sections and records the extractor version and page count in `ingest_metadata`. No schema change |
| OCR and text in images | Extractor code, run before the same native write. `ingest_metadata` can record `ocr: true` and the engine version. A queued run uses the existing `jobs` table. A new dependency or external service needs its own approval |
| More formats (PPTX, XLSX, HTML, EPUB) | `DocumentTextExtractor` already reads PPTX, XLSX and ODF. New readers add code and move the extension from `EXTRACT_WITH_AI` to `EXTENSIONS` in `UploadNativeDocumentAction` |
| Originals kept as attachments | A `source_external_records` row with `record_kind = attachment`, a child of the item's `item` record through `parent_record_id`, the storage key in `metadata`, and the lifecycle in `state` and `purge_after`. Needs a privacy, retention, export, erasure and backup decision first |
| Large, background or resumable uploads with a status per file | `connector_channels` (a managed intake channel), `connector_deliveries` (`delivery_key` unique per namespace for idempotent retries, `scratch_ref_ciphertext`, `purge_after`, `state`, `outcome_code`) and `connector_sync_work` (attempts). The reason codes of this version become `outcome_code` values |
| Re-extraction when the extractor improves | `item_revisions.metadata.ingest.extractor_version` finds the revisions an extractor version made. It needs the bytes again, so it applies to connector sources and kept originals: uploads without originals stay as they are |
| Connectors (Drive, Notion and others) | The same pipeline: bytes, extraction, Markdown sections, native-style publication with screening. The provider identity goes in `source_external_records` (`external_key`, `location_key`) linked to revisions through `source_revision_records`, the same lineage native items already write |
| Collaborative or rich editing | The canonical format stays Markdown with heading sections and stable anchors. A rich editor saves Markdown through the same native proposal with `base_revision_id` |
| Size and quota metering | `quotas` and `quota_usages` take string metrics such as `upload_bytes` or `upload_files`. `ingest_metadata.bytes` and the `document.uploaded` activity give the numbers |

## Alternatives considered

- **A `proposal_batch` per drop.** Its unique request index includes `api_key_id`, which is null on the web, so a browser retry would not be idempotent in the database. A repeated upload of the same file name is caught instead by the path: a published document conflicts, and an open draft by the same person is reported as already waiting.
- **A `connector_delivery` per file now.** It gives a durable status for background work, which this version does not have: a text file is read within the request. The table stays ready for it.
- **PDF and DOCX extraction in 1.0.** The extractor exists, but parsing untrusted binary files in the web process needs its own limits on time, memory and pages. The person's own AI already reads these files and saves the text over MCP.
- **Keeping originals.** Excluded by the 8 December decision. It would add stored personal data, export, erasure and backup work.

## Consequences

People can add text documents and notes from the app with the guarantees agents already have. A document longer than 64 KiB of text must be split. PDF and DOCX files need one more step through the person's AI until the app extracts them. The upload endpoint is a web route for signed-in people: agents keep writing text through `instituta_propose`.

## Links

- [ADR 0005 Native publishing rules and personal space](0005-native-publishing-rules-and-personal-space.md)
- [ADR 0012 Native document imports over MCP](0012-native-import-contract.md)
- [Privacy](../privacy.md)
