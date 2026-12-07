# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- **Fleet invitation flow** (#500): admins invite people by email with a role and optional company or product scope; the invitee opens a single-use hashed link (7-day TTL), sets a password or passkey via `@qiick/invitation-flow`, and lands signed in. Admins list, resend and revoke pending invitations; every step is audited. Public registration stays off.
- **Product blueprint adoption** (#499): pins and installs the app-ui develop registry items (shell, nav-user with `vX.Y.Z · sha` and Report a Bug, setup-closed, filter-bar, data-table with sticky Name/Actions, unsaved-changes guard, route progress, shared error page, format helpers, Teal theme, Cmd+K palette and `?` shortcuts). Replaces staged local copies; documents `roles-page` and `org-switcher` divergences (ScopeSwitcher remains the perimeter control). Adds `instituta:record-build` / `APP_BUILD` for the sidebar build line.
- **Organisation Git credentials in the UI** (#492, #496): admins manage encrypted, expiring host-scoped tokens under Settings → Integrations; repositories optionally link a credential from the same organisation and host. Secrets are write-only (masked last four), never returned by API/MCP, and reach Git only through `GIT_ASKPASS` / `--config-env`. The form guides token creation per host (GitHub fine-grained deep link, GitLab, Gitea/Forgejo, Bitbucket, generic HTTPS), offers **Test connection** via `ls-remote` without storing a failed secret, and after sync auth failures (`auth_required`) offers to add a credential from Repositories. Expired credentials stop sync with a clear message; admins get in-app and email reminders 14 days and 1 day before expiry. Beta databases need `migrate:fresh --seed` after upgrade.

### Changed

- **Shared selection controls** (#519): short choices use Select and time zones and repository credentials use searchable Combobox. The current time zone appears first. The app-ui #414 pin enables the F50 check and supplies trailing selection checks.
- **Git credential Test connection** reports success as a toast and failure as a destructive Alert at the top of the drawer body (forms.md test-action results); the Test control shows a spinner and disables the footer while running.
- **API key create uses a right drawer** with sticky header / scrolling body / sticky footer (forms.md); the secret still opens once in `ApiKeySecretDialog` after save. Dialog and drawer primitives match the sticky overlay layout (full height on phones). Create and settings footers use shared `FormFooterActions` (one primary, Cancel outline, loading disables all; app-ui#408).
- **Create API key modal aligned with Excubia / app-ui** (#505): shared intro, permissions, date-and-time expiry and IP/rate restrictions; Instituta Brain access stays after Permissions as a product exception.
- **Brain write kill switches removed** (#505): no `INSTITUTA_API_WRITE_ENABLED` / `INSTITUTA_MCP_WRITE_ENABLED`. A key may propose only with `brain:write` and an owner/member role; issuers cannot grant Write beyond their own propose ceiling. Writes remain proposals, never direct durable-store writes.
- **API key issuer check is organisation-bound** (#505): Write issuance looks up the creator's human principal in the key's organisation, so a guest seat elsewhere cannot refuse Write where the user is an owner or member.
- **Per-key rate limits are not capped by `INSTITUTA_MCP_RATE_LIMIT`** (#505): authenticated REST/MCP key traffic uses only `rate_limit_per_minute` on the key (form max 10000); the install MCP rate limit applies to unauthenticated / keyless traffic only.
- **Failed API-key authentication is rate-limited per IP** (#505): missing, unknown or invalid Bearer keys on REST and MCP count through `FailedAttemptLimiter` (`API_KEYS_FAILED_ATTEMPTS_PER_MINUTE`, default 20) so auth-before-throttle cannot be used for unlimited 401s.

- **Brain perimeter reads use typed candidate relations** (#503, qiick-io/laravel-access#141): bump `qiick/laravel-access` to the develop commit with named candidates, request-scoped memo and unrestricted fast path; register one candidate view per brain record type so `restrict()` / counts authorize that type without scanning `brain_perimeter_records`. Differential tests prove each candidate matches its union branch and that authorization stays identical across users, roles and scopes (including guest, company scope and write). Local MySQL 8.4.13 (2,500 items, 800 proposals, 3,311 projected rows): restricted proposal counts p50 35.7→16.5 ms, unrestricted 35.4→16.9 ms. Candidates are folded into `create_brain_perimeter_views` only (Instituta is unreleased); beta databases that already ran that migration must reset with `php artisan migrate:fresh --drop-views --seed`, then `php artisan instituta:setup-link`. `instituta:check` fails with that reset path when any candidate or the union is missing.
- **Inertia share and dashboard skip first-paint authorization COUNTs** (#494): shared `review` and `notifications` badges use `Inertia::defer`; `GapReportQueryService::openCount` is a SQL count of the same visibility predicate as the Gaps list; dashboard overview metrics load in one deferred group and reuse a single authorised item-id set; a per-request session bootstrap and scoped review-count memo resolve the perimeter and badge once per request. Review counts and visible scopes stay live (no cross-request cache) so a revoked seat or grant takes effect on the next request.

### Fixed

- **Header scope switcher row alignment and own-company naming** (#517): menu rows keep icons and names aligned and mark the selected scope with the Select check at the end of the row (never a radio dot; fleet single-choice picker rule); type badges carry hierarchy instead of per-row indent; the trigger drops the type chip so the organisation name keeps width and only gets a title when truncated; setup and `instituta:install` name the own company after the organisation while the type label stays **Your company**. Screenshots: `docs/screenshots/scope-switcher/`.

- **Proposal approval without a writable source** (#515). An accepted proposal records a materialisation failure and lets reviewers retry after adding a writable source. Each retry uses its own review branch. **Beta database reset required.** The retry counter is part of the `proposals` create migration. Confirm that the configured connection points to a disposable beta database before running `php artisan migrate:fresh --drop-views --seed`. This deletes all data in that database. Generate a new link with `php artisan instituta:setup-link` and use it to recreate the first owner.

- **Settings API keys no longer scrolls the page sideways** (#511): the settings content pane uses `overflow-x-hidden` so PageHeader/FilterBar's `-m-1` focus-ring inset cannot widen the pane; the keys table still scrolls inside `TablePanel` with sticky Name/Actions, and long principal names truncate. Browser coverage asserts `scrollWidth <= clientWidth` on the document and `[data-test="settings-content"]` for API keys and sibling settings pages at desktop and 390px. Screenshots: `docs/screenshots/api-keys-overflow/`.

- **Forms catalogue drift for shared settings surfaces** (#509): Instance → Mail gains a Templates tab (verification / reset / invitation × locales) with Delivery left as the shared env SMTP empty state until the fleet delivery form ships; Appearance accepts logo / dark logo / favicon uploads; Sidebar ships the shared module visibility and order editor; Access → Users keeps `username` and adds the Groups list column; Activity accepts multi `user_ids` (and still accepts legacy `causer_id`) plus JSON/CSV export. Screenshots: `docs/reviews/forms-instituta-2026-12-06/`. Account → API keys was already aligned in #506. Instance → Integrations Git credentials remain a documented product exception in app-ui.

- **Header scope switcher matches toolbar control height** (#507): the trigger uses the default `h-control` Button size (same as **New group** and other header actions) so the type chip has visible padding inside the border in light, dark and at 390px. The organisation chip reads **Whole organisation**, and the control keeps an accessible name (`Scope: …`). Instituta-local ScopeSwitcher (not `@qiick/org-switcher`); Excubia and Signaculum do not share this header pattern. Screenshots: `docs/screenshots/scope-switcher/`.
- **Header scope switcher no longer lists identical names** (#497): the control follows the app-ui org-switcher shell pattern — hierarchy with indentation, type badges (Organisation / Your company / Client / Product), short help text, unique accessible names ("Instituta, Organisation" vs "Instituta, Your company"), a clear selected scope on the trigger, and a static label (no menu) when only one scope is visible. Organisation and own-company data are unchanged. Screenshots: `docs/screenshots/scope-switcher/`.

- **MySQL flex wake no longer 500s the first request** (#486): Laravel Cloud's shared MySQL flex suspends after idle; a stale PDO handle then raises `2006 MySQL server has gone away` from `DatabaseStore` (maintenance/cache/session). Instituta keeps Laravel's stock single reconnect-and-retry (no custom multi-retry layer), disables persistent PDO, and sets `PDO::ATTR_TIMEOUT` from `DB_TIMEOUT_SECONDS` (default 15) so the reconnect can wait for the cluster to wake. See the deploy runbook.

### Security

- **Git credentials are organisation-scoped** (#522). `INSTITUTA_GITHUB_TOKEN` has been removed. Link an organisation credential on each private source before syncing. For proposal publishing, the linked credential needs write access to the repository and, on GitHub, permission to open pull requests.

- **Users and roles stay inside their organisation** (#434): on an install with several organisations, Access → Users listed every user and Settings → Roles every role, and the role form showed another organisation's role, to anyone with the show permission in one organisation. Users now lists only the members of the current organisation (a principal there, a role assigned in its team or a seat in one of its groups; inactive members included), and Roles only the global roles and the current organisation's. The same scopes (`User::visibleTo()`, `Role::visibleTo()`, `UserGroup::visibleTo()`) guard the role form, role and user changes, password resets, the assignable roles, the members and roles a group may take, the groups the user form may assign, the roles shown on Permissions and on Groups, and the users the command palette finds. An account that also belongs to another organisation keeps its login, profile, password and existence for the instance super-admin; an organisation admin changes only its roles and seats there, and replacing its groups keeps its other seats. Leaving the active state out of an update keeps it, and an organisation admin's group change never touches seats in another organisation's or a trashed group, nor logs them. A global role definition, and the permissions sync that reseeds the built-in ones, are changed only by the instance super-admin; a role name has one definition among the global roles and each organisation's, and grants are judged per definition, not per name; an organisation admin's new role belongs to their organisation, and a role of another organisation attached to a group grants nothing. The instance super-admin keeps the full view.

### Fixed

- **The filter bar never disappears on an empty list** (#422, qiick-io/app-ui#333): users, groups, clients, products, sources, proposals, gaps and API keys no longer hide the bar while the list is empty, so nothing jumps when the first record arrives. A search or filter that matches nothing keeps every control enabled and shows "No results for these filters" with **Clear all filters**. Before the first record the bar stays in place with its controls disabled (`aria-disabled`) above the onboarding empty state; groups keep it enabled for the trash filter. The `@qiick` registry pin moves to app-ui#333.

### Changed

- Remote MCP now advertises six Instituta tools with structured output and operation hints (#416). Item and section reads use `instituta_read`, semantic search uses `instituta_search`, and gap reports use `instituta_feedback`. Browse the catalog, maps and resolved views through MCP resources. Proposal decisions remain outside MCP, and the change proposal prompt labels every embedded section with its trust level.

- **Filter bar priority+ overflow and always-visible row actions** (#420, qiick-io/app-ui#328): the search sits left, Filters is always last (after the time range and the graph's view menu), and controls move into the Filters menu as the bar narrows. The menu shows chevrons on fields with a list, checkboxes for booleans, values only while a field filters, and ends with **Clear all filters**; Clear all resets the filters, the search and the time range in one visit on Activity, Session replay, Groups, Gaps, Proposals and Resolved. The activity and session time ranges default to all dates, so another range counts on Filters once it moves there. Row actions are always visible, and pinned and scrolling cells highlight together. Re-pulls `filter-bar`, `data-table` and the theme, adds the `filterBar.clearAllFilters`, `cleared` and `defaultValue` locale keys, and pins `@qiick` to `71f30d52240a88345dc6929bb6206c9828f81070` (app-ui develop after #328).
- Core schema aligned with the fleet decisions (2026-11-19 / 2026-11-20): additive migrations folded into `create_` tables (`.frozen` removed until the first stable tag); tenancy and brain web primary keys and FKs switched from ULID to UUID v7; `activity_log` morph ids widened to `string(64)` and `organisation_id` to `string(36)`; users gain `public_id` (UUID v7), nullable unique lowercase `username`, and nullable `password`; settings use the scoped shape (`scope`, `scope_id`, `group`, `key`); API keys rename `principal_id` to `owner_principal_id` with fleet FK actions and `dateTime` expiry columns; machine JSON errors use `error` instead of `code`; the initial-admin seeder is a no-op when the email already exists; source webhook secrets and Fortify 2FA secrets stay encrypted at rest.
- Inbound source webhooks now refuse GitHub/Gitea/Forgejo HMAC requests that are missing a delivery id with 400.
- `instituta:upgrade` follows the fleet clear-first configuration cache standard (app-ui #301, F35): it clears a stale cache, re-runs in a fresh process when one was present, re-checks before migrating, then runs the upgrade steps and `queue:restart` without rebuilding `config:cache`. The deploy pipeline owns cache rebuilding; [deploy runbook](docs/runbooks/deploy.md) documents the `APP_ENV` rules and recovery.

### Removed

- `database/migrations/.frozen` pre-tag baseline: additive migrations were folded into `create_` tables; the freeze blob returns at the first stable release (issue #74, superseded by the migrations-freeze-at-first-stable decision).

### Added

- **Fleet settings map v2** (#488): Account holds Profile → Security → Sessions → Connected apps → API keys; Instance adds Sidebar, Performance, Integrations and Mail (env empty state); Access keeps Roles and Permissions only; System holds Jobs and System; AI holds Models and Tools; Brain keeps Repositories only. Missing standard pages ship as wired status pages or PageEmptyState. Connected apps gains an admin Clients tab. Flow-parity copy: Save password, passkey empty string, required expiry wording. Standards and `@qiick` pins bump to app-ui `db58af6` (Mail in the Instance map). Public Fortify registration is removed; new users arrive through admin creation, CLI or setup.
- **Auth:** public self-registration and the Instance registration toggle are gone; `Features::registration()` is off.

- Accessibility Conformance Report (VPAT® 2.5 INT) and known-issues register under `docs/accessibility/`, with WCAG 2.2 AA verification notes in `docs/accessibility.md` (live axe + keyboard/SR code review on `develop` at `d0955dbe`).
- Remote MCP clients can connect using OAuth 2.1 with PKCE, client metadata discovery and 15-minute audience-bound access tokens (#336). OAuth grants intersect the live human perimeter. API keys used for MCP require a future expiry.

- Source trust ceilings and flags in knowledge payloads (#450). Context emits rules from approved authoritative sources. Frontmatter validates rule applicability, severity and typed graph relations with edge provenance.

- Stable item keys, canonical citations, move aliases and immutable vault snapshots (#448). Context returns a credential-bound session handle for historical reads, which reapply current permissions. The pre-release schema requires a fresh index from the source repositories.

- **Global search adopts the app-ui command palette standard** (#430, qiick-io/app-ui#343 and #345): the palette lists every page from the menus the user sees (the sidebar, the Review views and every Settings section) instead of a hand-written list, ranks the start of a name first, and keeps Recent to page ids per signed-in user, cleared on sign-out. `GET /search` adds clients of the organisation the user owns, and finds users, groups and roles as their index pages list and search them (members of the current organisation only, inactive users and usernames included, group descriptions, global and own-organisation roles; #434), each behind its policy, display fields only, ordered by prefix. The `@qiick` registry pin moves to qiick-io/app-ui `890b160`.
- Inbound source webhook replay protection: GitHub/Gitea/Forgejo HMAC webhooks require a delivery id (`X-GitHub-Delivery`, `X-Gitea-Delivery`, `X-Forgejo-Delivery`) and claim both the delivery id and a `sha256(body)` atomically after signature verification, scoped to the source, with configurable TTL (`INSTITUTA_WEBHOOK_REPLAY_TTL_SECONDS`, 24h default). Replayed deliveries or identical signed bodies with a new delivery id answer 200 `{"status":"duplicate"}` without syncing; replay-store and dispatch failures fail closed with 503. Standard Webhooks (`webhook-id` / `webhook-timestamp` / `webhook-signature`) are verified with a derived secret (`whsec_` + base64 of `hash_hmac('sha256', <source secret>, 'instituta-standard-webhooks-v1')`), including timestamp tolerance and replay protection, and are preferred when both header sets are present. A holder of the source secret can still send a different signed body with a new delivery id; this is acceptable because sync ignores the body, `SyncSourceJob` is unique per source for 600s, the endpoint is throttled at 60 requests a minute per IP, and an unchanged source costs one `git fetch`.
- Per-area access (#334): grants carry `areas` and `path_prefixes` lists (a migration carries the old single `area` and `path_prefix` over), user groups and API keys can be limited to some areas, one folder and (groups) a visibility, and the grants on one scope add up. **Contract:** the perimeter's `area` and `path_prefix` become `areas` and `path_prefixes` (lists; empty means no limit). Proposals, gap reports, notifications, sync reports, health and link rendering now stay inside the limits too; organisation-wide owner pages (clients, exports, activity log, agent calls) need an owner without limits. The demo seeds a "Marketing" group limited to brand, style and the glossary.
- Instance settings storage and admin pages (issue #123): `Setting` model + `SettingsRepositoryService`, General / Localization / Authentication & security, Appearance with Teal theme presets (copied from Signaculum/externa, trimmed).
- Section embeddings via `laravel/ai` (issue #65): `AI_EMBEDDINGS_ENABLED` off by default, local OpenAI-compatible provider, `instituta:embed`, `GET /api/v1/similar` (perimeter-scoped), JSON vectors on `item_sections`, re-index when the model version changes. Tests use `Embeddings::fake()`.
- Model-specific section embeddings (#449) with pgvector storage on PostgreSQL databases provisioned for it, exact SQL ranking and the current resource perimeter in the same query. Changed text is excluded until re-embedded. Pre-release installations need a fresh index and embedding backfill.
- Scoped brain graph at `/brain/graph/{item?}` via `@xyflow/react` with an in-app radial layout (issue #49).
- Reading-view light and dark screenshots under `docs/screenshots/` (issue #51); follow-up pattern proposal tracked as [app-ui#133](https://github.com/qiick-io/app-ui/issues/133).
- Browser axe smoke via `pestphp/pest-plugin-browser` and `tests/Browser/A11ySmokeBrowserTest.php`; `ui-quality` now passes `axe-test` so `ui-quality / accessibility` runs (issue #52).
- `brain:write` proposal contract surface (issue #54): `proposals` table, REST `/api/v1/proposals`, MCP `instituta_propose` / `instituta_list_proposals` / `instituta_update_proposal`, kill switches `mcp.write_enabled` / `api.write_enabled` (off by default), audit + activity without bodies.
- Human UI to list and accept/reject write proposals at `/brain/proposals` (issue #55).
- Accepted proposals materialise as reviewable git changes (issue #53): `MaterialiseProposalJob` writes under `storage/app/instituta/proposals/{id}` (never mutates a local source in place), pushes a branch for `git`/`github`, opens a GitHub PR when a token is set; the brain index is unchanged until a later sync.
- Organisation-scoped activity log UI at `/activity` (issue #78).
- Agency portal: clients list and scope switcher, create/edit client companies, manage products under a client, client subtree export zip (issues #79–#82).
- Offboarding erasure flow for client companies (issue #83).
- Per-tenant monthly quotas with enforcement on contract surfaces (issue #84).
- Session replay over `contract_calls` for organisation owners (issue #85).
- Auth-free `GET /health/live` and `GET /health/ready` probes with fail-closed readiness (issue #68).
- In-app notification centre (issue #129): database notifications, sidebar bell and drawer (`@qiick/notifications`), sound preference on the profile page; events for sync finished/failed, proposal opened/resolved, API key about to expire, and freeze activated (organisation-scoped).
- Optional command palette (issue #130): `@qiick/command-palette` + `keyboard-shortcuts` in `qiick-standards.json` `patterns`; ⌘K search of navigation, perimeter-scoped brain item titles, and allowed actions.

- Agent contract additions (#232–#239): embeddings of new and changed sections after every sync (when embeddings are on), a stable machine code on every contract error, batch section reads (`POST /api/v1/sections`, `instituta_get_sections`), a token estimate on every read, a ready-to-use context pack for a task (`GET /api/v1/context`), what changed since a date or version (`GET /api/v1/changes`), gap and contradiction reports from agents (`POST /api/v1/gaps`), and the brain's health after each sync (`GET /api/v1/health/brain`).
- Explorer (#260): a filesystem view of the brain (sources, folders, files) with the reading view beside it, replacing Map and Tree; a fixed file header with Propose change, generated-block notices (`<!-- name:begin -->` markers) and a mini-graph of the item's neighbours (#292, #296).
- Whole-brain graph (#261, #272–#291): a canvas graph of every item and link, laid out by d3-force in a Web Worker; nodes float, beams run along links, labels never overlap. Select to light neighbours with a preview card, Shift-click to trace the path between two items, drag nodes, minimap, pan and zoom, Constellations (grouped by area), Area and Review filters, colour by area or freshness, review signals, keyboard navigation with a list alternative, save as image; the view lives in the URL.
- Review inbox (#262): proposals and gaps as tabs under Review, with counts in the sidebar.
- Agent calls as an Activity tab with a standard detail panel (#263); client avatars and aligned client pages (#264).
- User groups like externa-core (#266), with brain access per group (#268).
- Brain assets (#314, #316): images (`png`, `jpg`, `gif`, `webp`, `avif`, `svg`) and PDFs enter the brain as files with metadata only (an optional `<file>.meta.yml` adds alt text, caption, tags), served inside the perimeter only (SVGs under a sandboxing CSP), previewed in the Explorer with Download and Used in, and shown where documents embed them; zip archives, fonts and Office files enter as download-only files. 20 MB limit; not a file manager.
- Document text (#318, #322): the text of PDFs (per page) and Office / OpenDocument files is read locally at sync time into searchable sections, through the same secret / PII scan as markdown (on a hit the text is withheld, the file stays). New dependency `smalot/pdfparser` (LGPL-3.0).
- Instituta's own logo and the Salvia theme preset by default (#271).
- `DemoAgencySeeder` (#323): a fictional agency, "Northwind Studio", for demos and screenshots.

- Serve perimeter-scoped rules and style playbooks through the MCP Skills extension (#417). The agent kit connects Codex or Claude Code and adds an Instituta pointer to the project's instructions (#350).

### Changed

- Initial super admin follows the shared fleet password rule: `local`/`testing` keep the `.env` password, while other environments create the admin only with an explicit, non-default password that passes `Password::defaults()`, and warn which condition failed when they skip. Seeding outside local/testing never modifies an existing user; `instituta:install` and `instituta:create-user` use the same check.
- Never-ingest denylist is configurable via `INSTITUTA_INGEST_DENYLIST` (issue #369): comma-separated, trimmed, lowercased, default empty. Hardcoded organisation names removed from config, code defaults, docs and tests.
- `docs/FORMAT.md` and `docs/CONTRACTS.md` are the approved working contract (issue #50). Until `v1.0.0-beta.1` they may still change in PRs labelled `area:contract` with a CHANGELOG entry and updated tests; from `v1.0.0-beta.1` they freeze (additive only).
- `docs/CONTRACTS.md` documents write proposal operations (§3.10–§3.12); keys may hold `brain:write` only when a write kill switch is on and the role is owner/member.

- Pages moved out of `/brain` (#259): `/explorer`, `/graph`, `/review`, `/clients`, `/activity`; repositories and API keys under Settings; old `/brain/*` links redirect.
- Header (#300, #304): the command palette opens from a search icon next to the sidebar toggle; both show a tooltip with their shortcut. Settings is the last item of the sidebar's Platform group (#320).
- Icon segmented controls show the icon only, the name in a tooltip (#306, #307); the list pagination keeps a compact page window at large page counts (#298).
- app-ui pins moved to v0.9.0 (#302, #309).

### Fixed

- Instituta migrates on MySQL again: the `quotas` unique key on `scope_type`, `scope_id`, `metric` and `period` was 3164 bytes under utf8mb4, past InnoDB's 3072-byte limit; the three strings are now 64 characters and the key 872 bytes (#356).
- `vitest` runs only the repo's own `resources/js` tests, no longer the example specs shipped in `vendor/`; the brain graph code uses full-word names, so `lint:standards` is green again (#313).
- Graph UI now returns 404 for an explicit item id outside the session perimeter (issue #75), matching reading-view behaviour.

- Brain pages follow the app-ui page pattern; section markdown renders in the reading view; wiki links resolve by title as well as file name (#245–#251).
- The Explorer header no longer repeats the summary or the title the breadcrumb shows (#294, #304); HTML comments are not shown as text.

### Security

- Isolation review pass (issue #75): extended cross-tenant coverage for graph UI, proposals UI, and the never-ingest denylist. Follow-up: ship HTTP security headers middleware before public exposure.

### Upgrade notes

These notes are for the eventual `v1.0.0-beta.1` cut (the release PR moves this section under `[1.0.0-beta.1] - YYYY-MM-DD`).

1. **Recreate the database.** This pre-stable alignment rewrites the `create_` migrations (ULID → UUID v7, folded additive migrations, scoped settings, users `public_id` / `username`). There is no forward migration path: run `php artisan migrate:fresh --seed` (or drop and reinstall). Do not upgrade an existing database in place.
2. Run `php artisan instituta:upgrade` (migrate, sync permissions, clear caches, `access:check`, `instituta:check`). Do not re-run `composer create-project` to update. If the install already ran `create_brain_perimeter_views` before #503 folded in typed candidates, reset the disposable beta database with `php artisan migrate:fresh --drop-views --seed` and issue a new setup link (`php artisan instituta:setup-link`); see [docs/upgrade.md](docs/upgrade.md#brain-perimeter-candidate-views-503).
3. Optional embeddings: set `AI_EMBEDDINGS_ENABLED=true` and configure an OpenAI-compatible embeddings endpoint (`config/ai.php`); then run `php artisan instituta:embed`.
4. Write proposals need a key with `brain:write` whose principal role may propose (owner or member). There is no install-wide write kill switch; issuers cannot grant Write beyond their own propose ceiling.
5. Search: PostgreSQL (tsvector) is the production driver; SQLite FTS5 for local/tests; MySQL search remains unsupported (501).
6. After the first tag, migrations are forward-only (`database/migrations/.frozen` + `migrations-frozen` workflow). Schema changes need a new migration.
7. Never-ingest denylist (#369): the built-in organisation names are gone. An install that relied on them must set `INSTITUTA_INGEST_DENYLIST` (comma-separated tokens matched case-insensitively on name, remote URL and path).

[Unreleased]: https://github.com/qiick-io/instituta-core/compare/HEAD...HEAD
