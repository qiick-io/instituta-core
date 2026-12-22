# Threat model

## Browser account lifecycle

An active browser session can act with the account's permissions. Each request checks that the account is active and that the browser's session version matches the version on the account. Deactivation and password replacement change that version and rotate the remember-me token. The browser making an authenticated password change receives the new version.

The account change and deletion of revoked sessions share a transaction when sessions use the application database. The version check also covers other session stores and a session that was already being written when revocation occurred. Requests already authorized before the change can finish.

## Agent lesson capture

A credential with access to the opted-in product can submit a situation, observed result and takeaway as a mistake or a success. This is an untrusted input channel. A compromised credential or a mistaken contributor can supply plausible false advice, claim policy authority, or include personal data. Describe the process and omit names and personal details.

Input validation bounds the text and screens for known patterns such as role markers, active markup and overt directives to disregard policy. The filter can miss persuasive or unfamiliar wording. Mandatory interactive human review is the security boundary for determining whether the lesson is accurate and safe to approve. The reviewer checks the exact text against the task record and governing rules. Approval binds the reviewed fields and requires the applicable four-eyes check.

Approved lessons remain untrusted evidence with a citation shell. Lesson prose is available to authorized human reviewers and in the submitter's personal export. Capture adds no lesson prose to search, context or the policy resolver. Rejection, approved removal and source erasure delete the structured prose. See [retention and personal export](privacy.md#export).

## Native publishing by agents

A credential with delegated publish access can automate ordinary native publication in Direct modes. A compromised credential could otherwise change the instructions that agents follow. Under the same locks used for native publication, submission checks the current item and the classification of the proposed result. A credential submission that affects authoritative rules or active decisions, including policy with a future effective date, or that increases document trust must wait for signed-in review. This also covers restores and batches. Lowering a source’s trust suppresses its authority on reads. Review still checks stored document trust so a later increase cannot make unreviewed changes authoritative. The review decision is made through the authenticated web session and uses live access and the scope’s existing four-eyes rule. Source-level trust increases use the existing human source-policy review. Git-backed changes continue through repository review.
