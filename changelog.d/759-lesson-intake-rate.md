### Changed

- **Agent lesson intake.** Each key has an hourly allowance of 30 submissions and a burst of 10 by default. Organisation owners can change these limits under **Settings → Brain → Agent lessons**.

### Upgrade notes

- A data migration removes the stored rows of the three retired daily draft limit settings, so `settings:verify` passes after the upgrade.
