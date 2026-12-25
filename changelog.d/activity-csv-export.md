### Security

- **Activity log CSV export.** The export now puts an apostrophe wherever a spreadsheet would start a formula: at the start of a cell, also behind invisible characters, and after a semicolon, tab or line break inside it, where Excel starts a new cell in languages such as Italian and German. Every cell is quoted, and a double quote after a backslash no longer ends its cell early. Before, logged text could run as a formula when someone opened the file in a spreadsheet. This is the fix of [GHSA-w464-5xjw-gqcv](https://github.com/qiick-io/externa-core/security/advisories/GHSA-w464-5xjw-gqcv).

### Upgrade notes

- A script that reads the activity log CSV export must read it without an escape character (RFC 4180) and expect the apostrophes. The JSON export does not change. Files exported before the upgrade stay as they are: export them again before you open them in a spreadsheet.
