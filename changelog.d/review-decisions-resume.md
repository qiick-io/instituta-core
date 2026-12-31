### Fixed

- **Review decisions.** A confirmed decision set now survives a database restart. When the connection drops, the job goes back on the queue and waits 30 seconds at first, up to 5 minutes, for up to an hour. An interrupted entry gets its processing attempt back, so a restart cannot mark it as exhausted. The next delivery continues from the entries already applied. Any other failure still ends in failed_jobs after three errors and also writes a critical log line.
