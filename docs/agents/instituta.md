# Instituta product rules

Read before editing the brain module, changing an ingest source or a public contract, changing the theme, or reviewing a migration or release.

Instituta is the operating company brain. Agents and humans query brand, rules, design systems, ideas and plans under one contract across MCP, REST and Artisan, with progressive disclosure. The product lives in one app repository (`qiick-io/instituta-core`). Keep `app/Brain` self-contained and independent of the rest of the app.

- Working name: no public publish (Packagist, GHCR, npm, domain). Repo stays private until the maintainer says otherwise.
- Never-ingest denylist: the instance setting `ingest_denylist` (Settings → Authentication & security), not an env value. Never proxy writes to other qiick products.
- `docs/FORMAT.md` and `docs/CONTRACTS.md` are public contracts once approved; change them only when the issue says so.
- Theme preset: **Salvia**, Instituta's own colour from the knowledge brand kit (`projects/qiick/instituta-brand.md`), shipped locally in `config/theme-presets.php` until app-ui has it as a registry preset. The standards block above still says Teal: it changes when app-ui does.
- Migrations may change until the first tagged release; after that they are forward-only (`migrations-frozen`).
- Visibility levels (`public` / `internal` / `restricted`): Public is everyone with brain access including guests; Internal is owners and members (default); Restricted is owners and keys allowed to read restricted content. UI copy lives under `brain.sources.visibilityMeanings` / `visibilityHelp`; behaviour is enforced by grants (`GrantOrganisationAccessAction` role ceilings) and API key `max_visibility` (`CreateApiKeyAction`).
