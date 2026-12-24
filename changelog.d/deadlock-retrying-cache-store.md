### Fixed

- **Rate-limited endpoints under load.** With the default `database` cache store, parallel requests could answer `500` when a rate limit window expired, because MySQL reports a deadlock and SQLite a locked database. The store now sends the refused write again. Limits still apply, and a store that keeps failing still refuses the request.
