### Security

- **API keys and connected apps.** Deactivating a person permanently revokes the API keys they and their agents own and their connected MCP apps. After reactivation, the person creates new keys and authorizes apps again.

### Upgrade notes

- `php artisan instituta:upgrade` revokes credentials left on accounts that are already inactive.
