### Fixed

- **Database upgrades.** An interrupted upgrade can resume adding the gap resolution and agent session schema. The upgrade also restores the gap resolution index if the earlier migration was already recorded without it.
