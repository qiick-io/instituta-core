### Security

- Upgrade Outbound to 1.0.0-rc.6 for [GHSA-rhg7-5ff2-679h](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-rhg7-5ff2-679h). The upgrade command re-encrypts stored webhook data before validating Outbound. Audit 1.0.0-rc.12 redacts more secret fields and improves account erasure.

### Upgrade notes

- Back up the database and drain web, queue, scheduler and delivery processes before switching builds. API key quota windows restart once. Follow the [26 December upgrade notes](docs/upgrade.md#package-release-candidates-of-26-december) to validate earlier Audit erasures and check whether Settings erasures need cleanup.
