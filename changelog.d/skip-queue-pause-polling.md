### Changed

- **Queue worker.** The worker no longer polls `queue:pause`, which cost two cache reads per loop on the database cache store. Stop the workers to contain a runaway job ([incident runbook](docs/runbooks/incident.md)).
