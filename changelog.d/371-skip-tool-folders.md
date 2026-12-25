### Security

- **Source sync.** Files in `.obsidian/`, `.trash/`, `.vscode/`, `.idea/`, `.vs/`, `.fleet/`, `.zed/` and `.history/` are never read, because they can hold plugin keys and deleted notes. The sync report lists them as skipped (#371).

### Upgrade notes

- Run `php artisan instituta:purge-vault-folders` to list items that an earlier sync indexed from `.obsidian/` or `.trash/`, and to remove them with their history. See [Obsidian settings and trash folders](docs/upgrade.md#obsidian-settings-and-trash-folders).
