### Changed

- **Queue worker.** The worker no longer polls `queue:pause`, which cost two cache reads per loop on the database cache store. `queue:pause` and `queue:resume` now refuse with an error instead of claiming a pause no worker reads. Stop the workers to contain a runaway job ([incident runbook](docs/runbooks/incident.md)).
