### Changed

- **Task records for lessons.** An agent that should propose a lesson about a task without a record now saves a short neutral record under `tasks`, reads it and cites it. It used to skip the lesson. In a Direct scope the record is published without review, and the lesson still waits for a person. Keys limited to folders need `tasks` next to `agent-lessons`. [User guide](docs/working-with-your-agent.md), [contract](docs/CONTRACTS.md#310-instituta_propose--post-proposals)
