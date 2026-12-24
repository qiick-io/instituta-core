### Added

- **Lessons of all products in one review.** A review key for the organisation or a client, and **Review → Proposals** with the organisation or a client selected, now list the lesson drafts of every product you own there. One set can hold up to 100 lessons from different products, so one key and one confirmation are enough. Four-eyes and the rule for the person who issued the key apply to each product. [Contract](docs/CONTRACTS.md#3135-instituta_reviews-and-instituta_review_prepare)

### Changed

- **Approving a lesson needs the second factor.** Approving a single lesson on its page, or resuming a suspended one, now asks for a passkey, or a password and authenticator code, as a list of decisions does. A recent password confirmation is no longer enough. Rejecting works as before.
- **Limits for lesson drafts.** The limits now apply to every lesson draft, also when the agent sends no `signal`. The keys of one person share 10 new drafts a day across all products, so they cannot use up the 20 of the organisation. [Contract](docs/CONTRACTS.md#310-instituta_propose--post-proposals)
- **Review list.** A lesson shows its takeaway and product instead of the same title on every row. A page has 20 entries, so **Select all** always fits in one list. Creation times are relative.
- **Lesson pages.** They show the name of the product and a readable expiry, and say when someone else has to approve your lesson.

### Fixed

- **Lessons from keys that members created.** An organisation or client key created by a member can propose lessons and save their task records in the products it covers.
- **Links to lessons.** A review link opens the lesson whatever is selected in the header.

### Security

- **More credentials are refused in proposals and sources.** The screen now detects the API keys of Instituta, Excubia, Signaculum and Externa, and tokens of Anthropic, OpenAI, Slack and GitLab.
