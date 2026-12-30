### Changed

- **Migrations.** Migrations are no longer edited in place before 1.0: every schema change is a new migration that upgrades a database with data, and upgrades no longer need a recreated database. The additive migrations already shipped stay as they are ([docs/convention-exceptions.md](docs/convention-exceptions.md)).
