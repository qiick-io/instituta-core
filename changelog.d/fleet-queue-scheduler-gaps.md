### Fixed

- **Concurrent upgrades.** A second `instituta:upgrade` on the same installation now stops immediately instead of running migrations alongside another deploy.