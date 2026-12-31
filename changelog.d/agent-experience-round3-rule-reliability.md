### Fixed

- **MCP lessons.** A recalled lesson that recommends the action a resolved governing rule forbids, on the same thing, is no longer delivered. It appears in `lesson_conflicts` with the rule it contradicts and asks the agent to follow the rule and report the conflict so a person can retire the lesson.
- **MCP read.** A missing or unreadable item, outline or section returns `[not_found]` instead of `item: null`. A lesson's path or ID opens its lesson section without an anchor.
- **MCP check.** Parallel calls on one session no longer wait on each other's lesson claims or delivery totals until the database deadline. A delivery total that fails after the claim is counted by the next usage rollup. A Git workflow description no longer brings in rules through change words such as "read" or "fix", and the new v8 action-check evals cover it.
