### Security

- **Packages.** Updated Access to 1.0.0-rc.10 (GHSA-7rvv-w5rp-w6m2), MCP OAuth to 1.0.0-rc.11 (GHSA-h4cv-jrq6-fh72) and Outbound to 1.0.0-rc.7 (GHSA-m74w-v24f-9vjr).

### Upgrade notes

- Outbound adds one table through an additive migration, which `instituta:upgrade` runs. See [the upgrade guide](docs/upgrade.md#package-security-releases-of-27-december).
