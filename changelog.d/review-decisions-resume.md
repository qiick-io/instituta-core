### Fixed

- **Review decisions.** A confirmed decision set no longer uses up its job retries while the database restarts. A lost connection puts the job back on the queue, with waits of 30 seconds up to 5 minutes, for up to an hour. The job then continues from the entries already applied. Any other failure ends in failed_jobs after three errors and also writes a critical log line.
