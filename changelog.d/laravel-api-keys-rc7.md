### Security

- **API keys.** An IP allowlist entry that covers the whole IPv4-mapped block, such as `::ffff:0:0/96`, no longer allows every IPv4 address: the key is refused. Requires `qiick/laravel-api-keys` 1.0.0-rc.7, which fixes GHSA-q7j7-787f-6jrg.
- **Dependencies.** `spomky-labs/pki-framework` 1.6.5 fixes GHSA-p4fv-3wh4-fgcj: a crafted certificate chain could take seconds to check.

### Upgrade notes

- No migration. Before you deploy, look for keys whose stored allowlist has an IPv4-mapped `/96` entry: they stop working. See the [upgrade guide](docs/upgrade.md#qiick-package-release-candidates).
