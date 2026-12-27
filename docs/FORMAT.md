# Instituta brain repository format

> **Working contract (approved 2026-11-13).** Until `v1.0.0-beta.1` this document may change; each change lands in a PR labelled `area:contract` with a CHANGELOG entry and updated tests. From `v1.0.0-beta.1` it is frozen (additive only, as excubia-core).

Source of truth for product intent: the Instituta design note in the private knowledge repo and `docs/agents/cursor-kickoff.md`. Where this file and the kickoff disagree, this file wins.

## 1. Purpose

A **brain repository** is a git tree of human-readable knowledge (brand, rules, decisions, design systems, plans) that Instituta can index and serve to agents and humans under progressive disclosure. Git is the durable store; the app graph and search index are derived from the filesystem at sync time.

Instituta never proxies writes to other products. Content is user-owned.

## 2. Repository layout

At the root of a compatible tree (or under a configured `path` inside a larger repo):

```text
instituta.json          # optional manifest (see §3)
README.md               # optional
<areas>/…               # markdown (and sidecars) grouped by meaning
```

There is no mandatory directory taxonomy beyond what adapters understand. Native Instituta trees SHOULD group by **area** (rules, decisions, style/brand, glossary, design system, plans, connected systems, notes). Adapters map foreign layouts (Basic Memory, shadcn registry, plain markdown docs) onto the same item model.

### 2.1 What is never ingested

A never-ingest denylist (the instance setting `ingest_denylist`, edited in Settings → Authentication & security) is matched case-insensitively on repository owner/name, remote URL, and path (enforced in the app layer and in the brain reader). The default list is empty; each install's super-admin adds the organisations it must refuse.

Also skipped by hygiene rules (minimal MVP scanner + path rules): `vendor/`, `node_modules/`, generated build output, chat dumps, binaries other than the assets of §7 (and assets over 20 MB, `asset_too_large`), and files that look like secrets / PII (private keys, API tokens, `.env` bodies, passwords in URLs, emails and phone numbers in bodies). Matches are never stored; the sync report records only that a file was skipped and why.

Folders where editors keep settings, plugin data or deleted notes are skipped at any depth before their files are read: `.obsidian/`, `.trash/`, `.vscode/`, `.idea/`, `.vs/`, `.fleet/`, `.zed/` and `.history/`. Names that continue `.obsidian` or `.trash`, such as `.obsidian-mobile/` and `.Trash-1000/`, count too. The sync report lists each file with the reason `path_hygiene:<folder>/`.

## 3. Manifest (`instituta.json`)

Optional. When present:

```json
{
  "format": "instituta",
  "format_version": 1,
  "name": "optional display name",
  "default_visibility": "internal",
  "trust_level": "untrusted",
  "areas": ["rules", "decisions", "style", "glossary", "design-system", "plans", "connected-systems", "notes"]
}
```

New sources default to `untrusted`. The operator sets the maximum trust level in the repository settings or with `php artisan instituta:source-trust <source-uuid> <level>`. The optional `trust_level` declaration accepts `untrusted`, `reference`, or `authoritative`. When the declaration is valid, indexing uses the lower of the declared and operator levels. If the manifest or declaration is missing, or the declaration is invalid, indexing uses the operator level. A promotion takes effect on the next sync. A demotion applies immediately, including to historical reads. Changing the source location or ref resets the ceiling.

Unknown keys are ignored by readers on a best-effort basis. `format_version` is an integer; readers MUST reject unsupported major versions explicitly.

The optional `default_visibility` declares a repository-wide level for files without their own visibility. The source setting in Instituta sets the default and widest visibility for every item. The manifest and file frontmatter can only narrow it.

## 4. Items

An **item** is one addressable unit of knowledge (usually one markdown file, or one logical unit derived from a registry / table).

### 4.1 Identity

| Field | Rule |
|---|---|
| `path` | Path inside the source, POSIX, no leading slash |
| `stable_key` | Unique within a source. Uses `stable_key`, `permalink`, or `key` frontmatter in that order. Defaults to the path without extension for markdown. |
| `type` | See §4.3 |
| `area` | See §4.4 |
| `title` | Frontmatter `title`, else first heading, else filename |
| `summary` | Frontmatter `summary`, else first paragraph cut at a fixed length (deterministic, no AI) |
| `visibility` | Effective `public` \| `internal` \| `restricted`, limited by the source setting |
| `resolution_key` | Optional; key used by product → company/client → organisation resolution (e.g. `brand.voice`) |

### 4.2 Frontmatter (YAML)

Native and Basic Memory notes use YAML frontmatter. Recognised fields (all optional unless noted):

| Key | Meaning |
|---|---|
| `title` | Display title |
| `summary` | Short summary for lists |
| `stable_key` / `permalink` / `key` | Stable item key for citations and path aliases |
| `type` | Item type |
| `area` | Area |
| `visibility` | Requested visibility level, which overrides the manifest default and can only narrow the source setting |
| `resolution_key` | Topic key shared by a fleet policy and its product exceptions |
| `decision_date` | When the decision was taken (ISO-8601 date) |
| `effective_date` | When it takes effect |
| `review_date` | When it should be reviewed / expires |
| `status` | `draft` \| `active` \| `deprecated` \| `superseded` (default `active`). A declared successor sets `superseded`. Search prefers active entries and resolution keeps active entries ahead of inactive ones (#218). |
| `superseded_by` | `stable_key` of the entry that replaces this one |
| `sections` | Map from section anchor to `status` and optional `superseded_by`. A section successor may use `stable_key#anchor`. A section cannot override an inactive item. |
| `canonical_key` | Stable key of the canonical note for a mirror. Search checks section text and scope before merging the two results. |
| `product` | Product slug or UUID that narrows an accessible parent note to a product. Omit it or use `fleet` for a fleet default in an organisation or company source. Sync reports an `unregistered_product` warning for a selector with no matching product in the source's organisation or company scope. |
| `tags` | List of strings, or one comma-separated string. See [Obsidian vaults](#81-obsidian-vaults) for tags in the text |
| `aliases` | Other names for the note, as a list or one comma-separated string. Wiki-links and search find the note by them |
| `severity` | `must`, `should`, or `may` for a rule |
| `applies_to` | Optional map of `products` (product UUIDs), `paths` (source-relative globs), `languages` and `tasks`. Each value is a list of strings. |
| `lesson_ending` | On a rule: the ID of the agent lesson it replaces, or a list of IDs. See [closing by sync](CONTRACTS.md#310-instituta_propose--post-proposals) |
| `relations` | Optional list of explicit edges with `relation` and `target` |
| `rejected_options` | On a decision: the options it considered and rejected. See [Rejected options](#421-rejected-options) |

Unknown frontmatter keys are preserved in the indexed `frontmatter` JSON blob. Malformed rule conditions or severity are reported at sync and keep the item in evidence only. Context selects rules whose known conditions match the request. The current context contract supplies the product selector. Rules with path, language or task conditions remain available as evidence with their applicability metadata.

A rule or decision in a product source applies only to that product. A parent note can also narrow its scope with `product` or `applies_to.products`. Give the fleet default and its product exceptions the same `resolution_key`. Keep distinct `stable_key` values and leave the fleet default active so it still applies elsewhere.

An eligible fleet rule and product rule that lack a shared `resolution_key` both remain governing.

Markdown notes can declare a successor with a `- superseded_by [[new-stable-key]]` bullet directly under `## Relations` or a banner such as `> **Superseded** by [[new-stable-key]].` at the top of the note, optionally after its title. The index takes a non-empty frontmatter `superseded_by` first, then the Relations bullet, then the banner's wiki target. A leading banner without a target still sets the note's status to `superseded`. A partly superseded banner also makes the whole note historical. To keep individual sections current, declare supersession on the affected anchors in `sections`.

Keep the key unchanged when moving a file. A keyless move is recognised when exactly one missing file and one new file have the same content. Set `stable_key` to the existing indexed key before a move that also edits the file or is otherwise ambiguous. The next sync preserves the item UUID and serves the former path as an alias. If a new keyless file takes that path, it receives its own generated key. Duplicate explicit keys fail the sync before publication.

#### 4.2.1 Rejected options

A decision can list the options it rejected, so that Instituta can warn an agent that is about to propose one again. The text section for people stays as it is.

```yaml
rejected_options:
  - key: agent-approves-alone
    option: Let an agent approve low-risk changes without a person
    reason: A misled agent could then change what other agents follow
    reconsider_when: Measured data shows no wrong approval in a long pilot
    aliases:
      - auto-approval
      - approvazione automatica
```

- `key` (a lowercase slug, unique in the decision), `option` and `reason` are required. `reconsider_when`, `aliases` and `reopened_by` are optional. `reopened_by` names the later decision that chose the option after all: its warning stops and the history stays.
- At most 20 options, 200 characters for `option` and `reconsider_when`, 400 for `reason`, and 10 aliases. Matching uses words, so an option in another language needs an alias.
- Only decisions keep them. A malformed list, or one on another type, gives no warnings and is reported in brain health as `invalid_rejected_options`. The rest of the document is read as usual.
- Instituta does not read options from headings such as "Alternatives", because such lists also hold options kept for later or chosen afterwards.
- Adding or changing only `rejected_options` keeps the approvals of agent lessons that depend on a decision in Git. Any other change in the same commit ends them as usual. For native decisions every edit ends them, so set the options when the decision is created.

**Three dates are separate.** Knowledge items never collapse decision / effective / review into one due date. Instituta is not a Gantt: no tickets, assignees, or progress bars in the format.

### 4.3 Types (non-exhaustive)

`note`, `decision`, `rule`, `reference`, `archive`, `convention`, `brand`, `glossary`, `plan`, `idea`, `component`, `token-set`, and further types adapters introduce. Unknown types are stored as opaque strings and remain listable and searchable. Indexed notes with `type: archive` remain available by exact citation. Search, context and active product resolution skip them. Decisions and references can supply evidence even when their source is authoritative.

### 4.4 Areas

| Area | Intent |
|---|---|
| `rules` | Coding and process rules |
| `decisions` | ADRs / recorded decisions |
| `style` / brand | Voice, visual brand |
| `glossary` | Shared vocabulary |
| `design-system` | Tokens, components, registries |
| `plans` | Plans and roadmaps (not tickets) |
| `connected-systems` | Pointers to other systems (no proxy) |
| `notes` | Catch-all notes |

## 5. Sections and typed blocks

Markdown bodies are split on headings. Each section has:

- `anchor` — slugified heading path (stable within the file)
- `heading`, `level`, `position`
- `body` — raw markdown for that section
- `blocks` — typed structure for agents and the reading view

### 5.1 Block types

| Type | Payload |
|---|---|
| `text` | Markdown / plain text |
| `image` | `path`, **mandatory** `alt`, optional `caption` (agents get path + alt + caption, never the binary). A local `path` is an `embeds` link to the asset (§7), and the reading view shows the picture |
| `table` | Narrative table (rendered as UI table) |
| `data-table` | Reference to a structured table key (§6) |
| `code` | Language + source |
| `callout` | `kind` in lower case (`note`, `warning`, `tip`, or any other word), `title` or null, and `text` |

## 6. Structured tables

Source-of-truth tables (colour tokens, app-ui / site-ui registries, lexicons) are **real rows**, not scraped markdown:

- `table_key` — stable within the item
- `columns` — JSON column definitions
- `values` — JSON row values
- `position` — order

Agents query rows through the contract `instituta_table` / `GET /items/{id}/tables/{key}`.

## 7. Assets and sidecars

Images (`png`, `jpg`, `jpeg`, `gif`, `webp`, `avif`, `svg`) and PDFs are **assets** (#311): files people keep in the brain next to their notes (logos, screenshots, brand sheets, specs). Archives (`zip`), fonts (`ttf`, `otf`, `woff`, `woff2`) and Office / OpenDocument files (`docx`, `xlsx`, `pptx`, `doc`, `xls`, `ppt`, `odt`, `ods`, `odp`) are assets too, **download only** (type `file`, #315): listed with their kind, format and size, always served as an attachment, never shown in the page. The brain keeps references next to the knowledge; it is not a file manager (fixed types, a size limit, read-only, no uploads). Each asset becomes an item of its own:

- stable key: its path, extension included (`brand/excubia/mark.svg`, never clashing with `mark.md`);
- title: the file name; type `image`, `document` (PDF) or `file` (download only); area from its top folder, like markdown;
- metadata only: content type, bytes, SHA-256, width × height (raster size or the SVG's `width` / `height` / `viewBox`), alt text and caption. **The bytes never enter the index or reach an agent**; agents read the description (format, size, dimensions, alt, caption, path) and where the file is used.
- The sync keeps a content-addressed copy of the bytes in the app's private storage, so people can view and download the file in the Explorer (inside their perimeter only; SVGs served under a sandboxing CSP).
- Files over **20 MB** are skipped (`asset_too_large`): the brain holds references, not media archives.

**Text of documents** (#317, #321). The text of PDFs (one section per page, up to 500 pages) and of Office and OpenDocument files (`docx`, `pptx`, `xlsx`, `odt`, `odp`, `ods`; one section per slide for presentations, one for the rest) is read **locally at sync time** (no file leaves the app, no model involved; PDFs with smalot/pdfparser, LGPL-3.0, used unmodified) and stored as sections. Search and agents read it like any other section, inside the same perimeter and visibility. The text passes the same secret / PII scan as markdown: on a hit the file stays (viewable / downloadable) and its text is withheld, reported as `text_withheld:<reason>` without the match. Scanned PDFs without a text layer, encrypted or malformed PDFs, and legacy binary Office formats (`doc`, `xls`, `ppt`) give no text.

A **sidecar** is optional. `<file>.meta.yml` (or `.meta.yaml`) next to the asset adds:

```yaml
title: Excubia mark
alt: The Excubia shield
caption: Dark variant, 512 px
tags: [brand, excubia]
visibility: internal   # optional, as for markdown
area: style            # optional
```

The sidecar is read with its asset, not as an item. A `<file>.md` next to an asset stays a markdown item of its own (for long write-ups about the file).

## 8. Links and the graph

The graph is **derived from the filesystem** at each sync, not hand-edited in the database.

- Plain markdown links and wiki-links become edges.
- Basic Memory `## Relations` lines (`- verb [[Target]]`) use a supported verb as an explicit relation. Unknown verbs are imported as derived `links_to` edges.
- Unresolved targets keep `target` text and nullable `to_item_id` until a later sync resolves them.
- Plain links and embedded assets create derived `links_to` and `embeds` edges.
- Native frontmatter `relations` can name a target path or stable key. The closed vocabulary is `links_to`, `embeds`, `supersedes`, `implements`, `applies_to`, `contradicts`, `depends_on`, `references`, `clarifies` and `related`. Unknown explicit predicates are reported and skipped. Graph payloads identify edge `origin` as `explicit` or `derived`.

### 8.1 Obsidian vaults

An Obsidian vault works as a source as it is. The `markdown`, `instituta` and `basic-memory` adapters read this syntax:

| Syntax | Behaviour |
|---|---|
| `[[Note]]`, `[[Note\|label]]` | A `links_to` edge. The target is a path, title, stable key, file name or alias, in any letter case. A title or file name wins over an alias |
| `![[Note]]`, `![[image.png]]` | An `embeds` edge. The reading view shows an image, and a card that links to any other file. Text of an embedded note is not copied in. A display size such as `\|300` is ignored |
| `![[image.png]]` in any folder | A bare attachment name matches a file with that name anywhere in the source. A file at the same relative path comes first, then the first match |
| `[[Note#Heading]]`, `[[Note#Parent#Heading]]`, `[[Note#^block-id]]` | The edge keeps the full target. The reading view opens the section, and graph edges give its anchor as `to_section`. If no section matches, the link opens the note |
| `[[#Heading]]` | A link inside the same note, without an edge |
| `^block-id` at the end of a line | Hidden in the reading view |
| `aliases` | See [frontmatter](#42-frontmatter-yaml) |
| `tags` and `#tag`, `#area/topic` in the text | All become tags of the item, as written. Tags in code are left out, and a tag needs a character that is not a digit. The index lists them under the `all_tags` frontmatter key |
| `> [!kind] Title`, with `+` or `-` | A callout in the reading view and a `callout` block (§5.1). `+` and `-` make it foldable |

The `body` of a note's first section ends with its aliases and frontmatter tags, so search finds them. The `markdown` of the section stays as written.

Not read: `.obsidian/` and `.trash/` (§2.1), canvas files (`unsupported:obsidian-canvas`) and Bases files (`unsupported:obsidian-base`). The sync report lists each one. Dataview queries and the syntax of community plugins stay plain text. Proposals write plain markdown.

## 9. Adapters

| Adapter | Input | Behaviour |
|---|---|---|
| `instituta` | Native layout + frontmatter | Canonical reader |
| `basic-memory` | Basic Memory markdown | Frontmatter; `## Observations` (`- [category] text #tag`); `## Relations` (`- verb [[Target]]`) |
| `shadcn-registry` | `registry.json` | Components → items / structured rows |
| `markdown` | Generic markdown docs | Sections by heading; deterministic summaries; sidecars |

Adapters produce the same item / section / block / link shapes so the contract DTOs stay adapter-agnostic.

## 10. Citations

Every piece of content returned to a caller carries a citation:

```json
{ "source": "<source id or name>", "path": "<path>", "section": "<anchor or null>", "commit": "<git sha or null>" }
```

List / search / outline responses cite enough to locate the item without bodies.

## 11. Progressive disclosure

- **List / search / outline** never return bodies.
- **Get / get-section / table** return content (typed blocks or rows) plus citation.
- Summaries are always deterministic (frontmatter or truncated first paragraph).

## 12. Validation

`instituta:read --path=<repo> validate` (and the equivalent reader API) checks:

- Parseable frontmatter where present
- Known visibility values: `public` / `internal` / `restricted`. On ingest, use the narrower of the source setting and the declaration in file frontmatter (or the optional manifest default). Items without a declaration inherit the source setting. Sync reports a `visibility_capped` issue when a declaration asks for wider access. Standalone reads without a registered source use the declaration or default to `internal`. Grant and key ceilings decide who can read each level. See [Who can read it](organising-your-brain.md#who-can-read-it-visibility).
- Image blocks with alt text
- Manifest `format_version` support
- Denylist hits (fail closed)

Validation does not require a database.
