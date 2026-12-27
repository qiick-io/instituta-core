### Added

- **Rejected options of decisions.** A decision can list the options it rejected in `rejected_options` frontmatter, or as a typed field when an agent creates or edits a native decision. Instituta stores them as data for the coming "already rejected" warnings, reports a malformed list in brain health as `invalid_rejected_options`, and keeps lesson approvals when only this field is added to a decision in Git ([format](docs/FORMAT.md#421-rejected-options)).
