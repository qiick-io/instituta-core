### Fixed

- **MCP reads on MySQL.** Session follow-ups, pinned reads and reads during a sync start from the revisions of the pinned snapshot. MySQL could plan them over every revision the organisation ever kept, which made them slower with each sync and used up the MCP database time budget.
