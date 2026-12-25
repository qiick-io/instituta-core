### Fixed

- **Settings in queue workers.** A long-running queue worker reads the instance settings again for each job, so a changed application name, language or logo no longer waits for a worker restart.
