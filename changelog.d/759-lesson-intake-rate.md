### Changed

- **Agent lesson intake.** Each key has an hourly allowance of 30 submissions and a burst of 10 by default. Organisation owners can change these limits under **Settings → Brain → Agent lessons**.

### Upgrade notes

- The three retired daily draft limit settings stay stored and declared, so `settings:verify` passes and a rollback keeps their values. They no longer apply.
