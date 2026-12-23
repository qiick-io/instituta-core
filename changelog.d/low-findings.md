### Changed

- **Sign-in.** The time and IP address of the last sign-in are now stored on the account, as the privacy page already described. Both were always empty before.
- **Names.** First and last names no longer accept control characters or text-direction overrides.

### Fixed

- **Lists.** A filter sent as a list in the address no longer returns a server error.
- **Users.** A person whose first and last name are very long can be created, and a renamed person shows the new name everywhere. A long name no longer covers the email column.
- **Groups and clients.** When two people create the same one at once, the second sees that the name or slug is taken.
- **Errors.** An unexpected error shows Instituta's own error page.
- **MCP.** Empty text in an argument of a review, source or admin tool gets a validation error.
- **Client erasure.** Notifications about the erased sources, proposals and gap reports are deleted too.
- **Invitations.** The scope field has a name for screen readers, and the expiry shows as a date.
- **Demo data.** The demo seeder stops before it stores anything when `INSTITUTA_LOCAL_SOURCE_ROOT` does not cover the demo files.
