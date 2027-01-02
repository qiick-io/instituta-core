### Security

- Upgrade Outbound to 1.0.0-rc.11, API Keys to 1.0.0-rc.13, MCP OAuth to 1.0.0-rc.15 and HTTP Basics to 1.0.0-rc.11. Debug dumps, JSON, exception reports and stack traces no longer show credentials, signing keys, webhook secrets, pending consent tokens or idempotency payloads. PHP serialization of these objects is now refused.

### Upgrade notes

- The usual upgrade applies Outbound's new migration, which adds `webhook_endpoints.slow_strikes` and `paused_until`. No configuration changes. After deploying, run `php artisan mcp-oauth:check`, `php artisan outbound:check` and `php artisan http-basics:check`.
