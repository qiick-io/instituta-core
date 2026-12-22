# Threat model

## Browser account lifecycle

An active browser session can act with the account's permissions. Each request checks that the account is active and that the browser's session version matches the version on the account. Deactivation and password replacement change that version and rotate the remember-me token. The browser making an authenticated password change receives the new version.

The account change and deletion of revoked sessions share a transaction when sessions use the application database. The version check also covers other session stores and a session that was already being written when revocation occurred. Requests already authorized before the change can finish.

## Brain usage history

Each context, search and read call records which items and sections it returned. The caller's question, requested anchors and client name are untrusted text and are not stored. A section anchor is made from its heading, which can name a person, so it is stored as a hash keyed with the application key. A client name only selects one label from a fixed list. The client reports its own name, so the label is not evidence of identity and grants no access.

Daily totals are not filtered by perimeter. `top_visibility` keeps the highest visibility among the returned items, so a reader of the totals can exclude calls above a viewer's limit. Code that displays item totals must join the live perimeter query. Client erasure deletes the client's totals and detaches its products from calls made with organisation-wide keys. Erasure, the rollup and lesson deliveries lock the organisation first, so a total cannot return after erasure.

## Agent lesson capture

A credential with access to the opted-in product can submit a situation, observed result and takeaway as a mistake or a success. This is an untrusted input channel. A compromised credential or a mistaken contributor can supply plausible false advice, claim policy authority, or include personal data. Describe the process and omit names and personal details.

Input validation bounds the text and screens for known patterns such as role markers, active markup and overt directives to disregard policy. The filter can miss persuasive or unfamiliar wording. Mandatory interactive human review is the security boundary for determining whether the lesson is accurate and safe to approve. The reviewer checks the exact text against the task record and governing rules. Approval requires recent identity confirmation and the applicable four-eyes check. It binds the exact reviewed text, revision, scope, expiry, evidence pins and product policy. Existing pilot approvals without that binding cannot be recalled.

An opted-in product can deliver the approved takeaway as quoted, untrusted evidence after governing context. It remains outside search and policy resolution. The caller must hold a credential for the exact product, and live source, item and pinned task-record access, approval, revision, suspension and expiry are checked on each request, including pinned sessions and exact lesson section reads. A reader who loses evidence access gets no lesson text or evidence reference. A product hint adds no access. Rejection, approved withdrawal and user or source erasure delete the structured prose and associated deliveries. Snapshot selection precedes the final live eligibility check. An in-flight response or a previously delivered transcript may still contain the lesson. See [retention and personal export](privacy.md#export).

The review displays readable pinned records as titles and links. Opening a task record is a separate access-checked operation, and approval rechecks that the pinned revision is still current. A hostile record cannot execute a tool or change lesson authority. Plausible false advice and reviewer fatigue can survive screening. Matching scores only the reviewed situation and the caller's task or follow-up focus. The server limits deliveries per call, excludes repeated deliveries in a session and rechecks approved text with current screening. Operators can suspend recall for the product immediately. Agents apply the governing pack before considering a lesson.

Clients should send a short description of an error in `lesson_focus` and omit raw payloads and secrets. Instituta uses the field for local matching and excludes it from delivery metrics, response content and embedding requests. Operators should keep full MCP body capture disabled in proxies and monitoring.

Restore backups while traffic and workers are isolated. Quarantine drops restored lesson payloads and disables capture and recall, since the backup could predate a withdrawal or erasure. Follow the [restore runbook](runbooks/backup.md#restore).

## Native publishing by agents

A credential with delegated publish access can automate ordinary native publication in Direct modes. A compromised credential could otherwise change the instructions that agents follow. Under the same locks used for native publication, submission checks the current item and the classification of the proposed result. A credential submission that affects authoritative rules or active decisions, including policy with a future effective date, or that increases document trust must wait for signed-in review. This also covers restores and batches. Lowering a source’s trust suppresses its authority on reads. Review still checks stored document trust so a later increase cannot make unreviewed changes authoritative. The review decision is made through the authenticated web session and uses live access and the scope’s existing four-eyes rule. Source-level trust increases use the existing human source-policy review. Git-backed changes continue through repository review.
