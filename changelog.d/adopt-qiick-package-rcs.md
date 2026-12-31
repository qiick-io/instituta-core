### Changed

- **Packages.** Updated Access to 1.0.0-rc.15, API Keys to 1.0.0-rc.12, Audit to 1.0.0-rc.17, HTTP Basics to 1.0.0-rc.10, MCP OAuth to 1.0.0-rc.12, Outbound to 1.0.0-rc.9 and Settings to 1.0.0-rc.9.
- **Activity log.** The audit chain initialisation and review events and the first instance administrator setup have labels in every language.
- **Upgrade.** When audit chain initialisations await review, `instituta:upgrade` finishes and prints one acknowledgement call per record.

### Upgrade notes

- Review and acknowledge each audit chain initialisation that `audit:verify --json` lists; until then `audit:verify` exits 2 and the purge skips that chain. AI clients with a redirect URI that MCP OAuth now refuses are blocked. See [the upgrade guide](docs/upgrade.md#package-releases-of-31-december).
