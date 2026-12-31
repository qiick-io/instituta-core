### Fixed

- **MCP during reviews.** A queued review chunk commits after about one second and continues in the next chunk. Before, it held the organisation row for the whole chunk, and agent calls in that organisation timed out on their audit, session and lesson records.
