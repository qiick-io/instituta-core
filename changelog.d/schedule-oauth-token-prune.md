### Fixed

- **Expired OAuth tokens.** The tokens and authorization codes of AI clients are deleted 30 days after they expire, by the daily `instituta:prune-oauth-tokens`. Until now nothing deleted them.

### Upgrade notes

- The first run deletes the whole backlog, in batches of 500 rows. Run `php artisan instituta:prune-oauth-tokens --dry-run` to count it first, and remove `passport:purge` from any external scheduler. See [Expired OAuth tokens](docs/upgrade.md#expired-oauth-tokens).
