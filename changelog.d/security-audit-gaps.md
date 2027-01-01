### Security

- **Account recovery.** Administrator email changes notify the previous address. A changed address must be verified before it can receive or redeem a password reset.
- **Identity confirmation.** Personal and client exports and sensitive lesson submissions require confirmation for the particular request.
- **Database logs.** Database failures record the exception class and normalized codes without SQL, bound values, or raw exception context.

### Upgrade notes

- Existing unverified email addresses must be verified before password recovery. Earlier records cannot distinguish an initial unverified address from a changed one.
