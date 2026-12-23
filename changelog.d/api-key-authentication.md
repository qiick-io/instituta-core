### Security

- **API keys.** A key whose stored IP allowlist cannot be read is now refused. It was treated as a key without an allowlist before. The console commands that use `INSTITUTA_API_KEY` refuse it too.
- **API keys.** `qiick/laravel-api-keys` now verifies every key on REST and MCP. An address outside the allowlist, a wrong secret and another organisation all get the same `401 unauthenticated` answer.

### Upgrade notes

- Existing API keys keep working: the stored hashes are unchanged and there is no migration.
- A request from outside a key's IP allowlist now gets `401 unauthenticated` instead of `403 forbidden`. When the cache store that counts attempts is down, API and MCP requests get `503 request_failed`.
- An allowlist refuses every address when it holds an entry that is not a valid address or CIDR, or an IPv4-mapped CIDR of `/96` or shorter such as `::ffff:0:0/96`. The form has never accepted such an entry.
- SQLite connections now open write transactions with `IMMEDIATE` and wait up to 5 seconds for a lock.
