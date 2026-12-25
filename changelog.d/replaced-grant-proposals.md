### Fixed

- **Proposals after connecting an app again.** When you approve the same connected app again, for example to add permissions, its open proposals and lesson drafts can still be approved. Before, every approval failed because the earlier connection had been revoked. Revoking a key or connection still stops its open proposals. [ADR 0029](docs/adr/0029-carry-proposals-to-the-replacing-grant.md)
- **Reasons in reviews.** `instituta_reviews`, the proposal page and the confirmation page now agree on whether a proposal can be approved. They say if the key behind it was revoked, expired or replaced, and what to do. The pages also name the key and the time.

### Upgrade notes

- `php artisan instituta:upgrade` links connections that were replaced before this release to the ones that took over, so their open proposals can be approved without proposing them again. [Details](docs/upgrade.md#proposals-of-an-app-you-connected-again)
