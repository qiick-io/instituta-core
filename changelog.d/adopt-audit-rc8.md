### Changed

- **Old activity log entries lose their visitor details.** The daily purge permanently removes the IP address, user agent and sign-in identifier from entries that "Latest entries kept per log" keeps past the maximum age, and never before 730 days. The entry itself stays, and entries under a legal hold are not touched. Settings → General says so and shows how many entries the last purge changed. The page where a person confirms shorter retention says so too. The time and database limits of the purge now also apply to purges run by hand. Requires `qiick/laravel-audit` 1.0.0-rc.9.
- `qiick/laravel-api-keys` 1.0.0-rc.6: `api-keys:check` checks the cache store that the limiter really uses.

### Security

- `qiick/laravel-mcp-oauth` 1.0.0-rc.8 fixes GHSA-hfwj-wjw8-8w2w: `prompt=none` returns its error to the client only when the signed-in user has an active grant for that client. Other requests get HTTP 400 `interaction_required`. No migration.

### Upgrade notes

- No migration. The first purge after the upgrade (daily at 03:00 UTC) removes these details from old entries. Rolling back the code does not bring them back, only a database backup taken before that purge does. To keep them, set `'retention' => ['context_keys' => []]` in `config/audit.php` in the same deployment. See the [upgrade guide](docs/upgrade.md#qiick-package-release-candidates).
