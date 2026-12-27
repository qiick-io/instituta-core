### Fixed

- **API keys.** Choosing **Maximum available** grants **Publish native changes** and **Request native deletions** when the issuer can delegate them, including after Brain is lowered to Read and Maximum available is chosen again. A new key still starts with those grants off. Raising only Brain to Write leaves them off.
- **API keys.** Creating a key with Brain **No access** is refused again. An empty agent name still shows the missing-name message and focuses that field.

### Changed

- **API keys.** The create-form descriptions of **Publish native changes** and **Request native deletions** are one or two sentences. The longer explanation is behind the row help control.
