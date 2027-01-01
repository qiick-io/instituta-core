### Security

- **Account recovery.** Accounts created by administrators receive a verification link, and administrator email changes notify the previous address. Email-based password recovery requires a verified address.
- **Identity confirmation.** Personal and client exports and sensitive lesson submissions require confirmation for the particular request.
- **Database logs.** Database failures record the exception class and normalized codes without SQL, bound values, or raw exception context.

### Upgrade notes

- Existing accounts with unverified addresses must verify before using password recovery. See the [upgrade instructions](UPGRADING.md#email-verification-and-password-recovery) for the read-only account lookup and recovery steps.
