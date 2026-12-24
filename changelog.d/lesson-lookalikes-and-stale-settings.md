### Security

- **Look-alike letters in lessons.** A lesson is refused when a word mixes Latin letters with Cyrillic or look-alike Greek ones, or when the text has blank Braille patterns or private-use characters. Whole words in another script still work. An approved lesson with such text is no longer delivered.

### Fixed

- **Lesson settings over MCP.** `instituta_settings_update` now checks `expected_value` whenever it would store an inherited value or remove the settings of products below. Repeating a finished change still succeeds. [Contract](docs/CONTRACTS.md#3136-instituta_structure_update-and-instituta_settings_update)
