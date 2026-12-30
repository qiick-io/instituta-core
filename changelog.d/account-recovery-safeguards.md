### Security

- Factor recovery signs out other browsers. Administrator email changes notify the previous verified address. Password changes notify the verified account address, and password recovery or an administrator setting a password ends connected-app access.
- Factor recovery and password resets by email or by an administrator revoke directly user-owned API keys, closing access that could survive recovery. Organisation and agent keys stay active.
- Authenticator setup secrets are served with an explicit no-store policy. Delegation checks use the role definition for the current organisation.
