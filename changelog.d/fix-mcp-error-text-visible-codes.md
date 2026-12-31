### Changed

- MCP tool and JSON-RPC errors now repeat the machine code, validation field names, and `retry_after_seconds` in the text clients show to models, not only in `instituta/error` metadata. Visible prefixes for database timeouts and temporary unavailability change from `[request_failed]` to `[database_timeout]` and `[database_unavailable]`; structured `instituta/error` codes are unchanged.
