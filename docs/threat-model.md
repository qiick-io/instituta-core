# Threat model

## Browser account lifecycle

An active browser session can act with the account's permissions. Each request checks that the account is active and that the browser's session version matches the version on the account. Deactivation and password replacement change that version and rotate the remember-me token. The browser making an authenticated password change receives the new version.

The account change and deletion of revoked sessions share a transaction when sessions use the application database. The version check also covers other session stores and a session that was already being written when revocation occurred. Requests already authorized before the change can finish.
