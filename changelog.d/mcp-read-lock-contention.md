### Fixed

- **Context and lessons.** Context can return its governing guidance and a lesson retry hint while MySQL is busy. When the application can queue read audits in the same database, contended audits are queued with quota admission instead of waiting for the writer.
- **Lesson delivery counts.** The scheduled usage rollup counts MCP deliveries, so building a context response avoids updating a shared daily total.
