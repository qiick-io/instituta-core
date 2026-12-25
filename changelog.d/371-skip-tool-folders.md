### Security

- **Source sync.** Files in `.obsidian/`, `.trash/`, `.vscode/`, `.idea/`, `.vs/`, `.fleet/`, `.zed/` and `.history/` are never read, and neither are variants such as `.obsidian-mobile/` and `.Trash-1000/`, because they can hold plugin keys and deleted notes. The sync report lists them as skipped (#371).

### Upgrade notes

- Run `php artisan instituta:purge-skipped-folders` after the first sync to list items that an earlier sync indexed from these folders, and to remove them with their history. See [Editor and trash folders](docs/upgrade.md#editor-and-trash-folders).
