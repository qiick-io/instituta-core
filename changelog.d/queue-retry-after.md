### Fixed

- **Queue workers on Redis or Beanstalkd.** Indexing and source changes that take longer than 90 seconds are no longer started a second time while the first run continues: the queue now waits 360 seconds, as the database queue already did.

### Upgrade notes

- If you set `DB_QUEUE_RETRY_AFTER`, `REDIS_QUEUE_RETRY_AFTER`, `BEANSTALKD_QUEUE_RETRY_AFTER` or an SQS visibility timeout, raise it above 300 seconds.
