### Changed

- Update Outbound, HTTP Basics, API Keys and Settings to their latest release candidates and use the public Outbound APIs for destination checks and test fixtures.
- API Keys rc.11 classifies export records with a null owner principal as attributed references when attribution applies.

### Security

- API Keys rc.11 rejects exposed credentials immediately, including secrets in rotation grace, and uses zero grace when rotating an exposed key.
- Requests with a missing or invalid client address share a failed-attempt limit and receive HTTP 429 while that limit is exhausted.
