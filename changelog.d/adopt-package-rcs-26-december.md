### Security

- Upgrade Outbound to 1.0.0-rc.6 for [GHSA-rhg7-5ff2-679h](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-rhg7-5ff2-679h). The upgrade command re-encrypts stored webhook data once, commits only after strict Outbound validation passes, and refuses legacy values on later upgrades. Audit 1.0.0-rc.12 redacts more secret fields and improves account erasure.

### Upgrade notes

- Back up the database and drain web, queue, scheduler and delivery processes before switching builds. The upgrade keeps cache-backed maintenance active until `php artisan up`. API key quota windows restart once. Follow the [26 December upgrade notes](docs/upgrade.md#package-release-candidates-of-26-december) to validate earlier Audit erasures and check whether Settings erasures need cleanup.
