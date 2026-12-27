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
- **Limits.** The limit that counts is the 64 KiB of normalised text that every native document holds; the page states it before a file is chosen, and a longer file is refused with `text_too_long`, never cut. Raw files are bounded at 128 KiB plus a byte order mark (room for 64 KiB of text with Windows line ends) and refused with `too_large` before they are read. 10 files per drop, one request per file, at most 20 requests a minute per person. Binary, invalid or empty text is refused with `unreadable`. The connectors spec proposed 20 MiB for extracted formats; that number returns with them.
- **One delivery per file.** Every file claims a `connector_deliveries` row in the managed upload channel of the scope's native store (`connector_channels`, provider `native`, kind `managed_upload`, one per store). The browser sends a UUID per file and reuses it on retries; `delivery_key` is its hash and `dedupe_namespace` hashes the person and the scope, so the unique index claims the request atomically. A retry of a saved file returns the same proposal (`connector_deliveries.proposal_id`, new and nullable), a request still running is refused with `in_progress`, and a refused or failed one is taken over by the next attempt. States: `received`, `processed`, `rejected`, `failed`; `outcome_code` holds `published`, `in_review` or the refusal reason.
- **The destination is pinned.** The page sends the scope it shows; if the session's scope changed in another tab, the file is refused with `scope_changed`. The note editor sends the same pin.
- **Replacement keeps Evidence only.** A replacement would keep the target's type and trust, so an upload may only replace an untrusted native document. The proposal refuses any other target, and publication checks again, because a person may raise the trust while the upload waits for review.
- **Provenance envelope per revision.** A new nullable JSON column, `proposals.ingest_metadata`, carries the envelope from the upload to publication. The publisher copies it to `item_revisions.metadata.ingest`. Only the upload action sets it, never request input. Version 1: `schema` (1), `delivery_id`, `format` (`md`, `markdown`, `txt`), `bytes`, `extractor` (`native-text`), `extractor_version` (1). The document's stable ID is the item's generated `stable_key`, independent of the file name. Defaults for absent fields: no envelope means a note, an agent write or an older document; no `original` means the bytes were not kept; no `pages` means one text part.
- **File text is data.** It is stored as untrusted Markdown content, so agents receive it as Evidence only with its source and trust label. Only a person with the trust permission can raise it later. Frontmatter in an uploaded file cannot change type or trust, because native documents only take typed fields from the validated proposal. Instituta has no detector for instruction patterns in text: the controls are the trust label, the quoting of evidence and the review rules, not a filter.

## How the full version fits without a schema change

| Later capability | What it uses |
| --- | --- |
| PDF and DOCX extraction | `DocumentTextExtractor` already reads PDF (with page limits) and DOCX locally for Git assets. The upload action calls it, turns PDF pages into `## Page N` sections and records the extractor version and page count in `ingest_metadata`. No schema change |
| OCR and text in images | Extractor code, run before the same native write. `ingest_metadata` can record `ocr: true` and the engine version. A queued run uses the existing `jobs` table. A new dependency or external service needs its own approval |
| More formats (PPTX, XLSX, HTML, EPUB) | `DocumentTextExtractor` already reads PPTX, XLSX and ODF. New readers add code and move the extension from `EXTRACT_WITH_AI` to `EXTENSIONS` in `UploadNativeDocumentAction` |
| Originals kept as attachments | A `source_external_records` row with `record_kind = attachment`, a child of the item's `item` record through `parent_record_id`, the storage key in `metadata`, and the lifecycle in `state` and `purge_after`. Needs a privacy, retention, export, erasure and backup decision first |
| Large, background or resumable uploads with a status per file | The managed upload channel and its deliveries, already written in 1.0, plus a staged manifest and `connector_sync_work`, as described below |
| Re-extraction when the extractor improves | `item_revisions.metadata.ingest.extractor_version` finds the revisions an extractor version made. It needs the bytes again, so it applies to connector sources and kept originals: uploads without originals stay as they are |
| Connectors (Drive, Notion and others) | The same pipeline: bytes, extraction, Markdown sections, native-style publication with screening. The provider identity goes in `source_external_records` (`external_key`, `location_key`) linked to revisions through `source_revision_records`, the same lineage native items already write |
| Collaborative or rich editing | The canonical format stays Markdown with heading sections and stable anchors. A rich editor saves Markdown through the same native proposal with `base_revision_id` |
| Size and quota metering | `quotas` and `quota_usages` take string metrics such as `upload_bytes` or `upload_files`. `ingest_metadata.bytes` and the `document.uploaded` activity give the numbers |

## Durable contract for the full version

These rules apply when PDF, DOCX, OCR, originals, large uploads or connectors arrive. None needs a new table; the columns marked new are additive and nullable.

- **Staged bytes.** A large or resumable upload stores its bytes on the private disk and writes an encrypted manifest to `connector_deliveries.scratch_ref_ciphertext`: storage key, SHA-256, size, media type and, for multipart uploads, the ordered part keys and hashes. `purge_after` bounds it. States add `staged` (bytes complete, waiting for a worker) and `expired` (purged before processing). The scratch reference is cleared and the bytes deleted on `processed`, `rejected` or `expired`, as the email-in fixture in `ConnectorSchemaTest` already shows.
- **Workers.** A `connector_sync_work` row with `delivery_id` and `attempts` drives extraction. Before publishing, the worker rebuilds the uploader's perimeter from the principal, checks that the scope, its native source and the person's write access still hold, and that the source is not being moved. Any failure ends in `rejected` with a reason.
- **Extraction limits.** Before PDF, DOCX, PPTX, XLSX, HTML, EPUB or OCR are accepted, extraction runs in an isolated worker process with time and memory limits, an aggregate expanded-byte limit across archive entries, page and output limits, and the extracted text and document metadata are screened before publication.
- **Provenance.** The envelope gains `original` (`{record_id, sha256}` of a kept attachment, or `{provider, object_id, version}` for a connector), `pages`, and `ocr` with its engine and version. Output revisions link back through `item_revisions.proposal_id` and `source_revision_records`.
- **Originals and re-extraction.** A kept original is a `source_external_records` row with `record_kind = attachment`, a child of the item's `item` record, its storage key and hash in `metadata`, and its lifecycle in `state` and `purge_after`. Re-extraction reads the attachment linked to the revision being redone, or fetches the same provider version; a revision without either can be redone only if the person uploads the file again. Originals discarded in 1.0 are not recoverable.
- **Retention, erasure and export.** Delivery rows hold no content and are kept for 30 days (`purge_after`), then may be pruned; they go with the native source when it is removed (`PurgeSourceDependenciesAction` deletes the channel and its deliveries). Extracted text follows the revision history. Kept originals would join the client export and erasure, and need the privacy decision first.
- **Quota.** Charging is tied to the delivery: a `quota_usages` increment for `upload_files` and `upload_bytes` happens once, when a delivery first reaches `processed`, so replays and retries count once.
- **Long documents.** A document over the native limit becomes one logical document: a parent item record with ordered child items through `parent_record_id`, each with stable section anchors, published, replaced and pruned together.

## Alternatives considered

- **A `proposal_batch` per drop.** Its unique request index includes `api_key_id`, which is null on the web, so a browser retry would not be idempotent in the database. The delivery key is. Beyond retries, a second drop of the same file name is caught by the path: a published document conflicts, and an open draft by the same person is reported as already waiting.
- **PDF and DOCX extraction in 1.0.** The extractor exists, but parsing untrusted binary files in the web process needs its own limits on time, memory and pages. The person's own AI already reads these files and saves the text over MCP.
- **Keeping originals.** Excluded by the 8 December decision. It would add stored personal data, export, erasure and backup work.

## Consequences

People can add text documents and notes from the app with the guarantees agents already have. A document longer than 64 KiB of text must be split. PDF and DOCX files need one more step through the person's AI until the app extracts them. The upload endpoint is a web route for signed-in people: agents keep writing text through `instituta_propose`.

## Links

- [ADR 0005 Native publishing rules and personal space](0005-native-publishing-rules-and-personal-space.md)
- [ADR 0012 Native document imports over MCP](0012-native-import-contract.md)
- [Privacy](../privacy.md)
