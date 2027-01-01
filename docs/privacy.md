# Privacy

What personal data Instituta stores, why, for how long, where it goes, and how a person gets a
copy of it (fleet conventions F29 and F37). Instituta sends no telemetry. The brain it indexes
(brand, rules, plans) is company knowledge, not data about people, except where noted below.

For the cookies, browser-storage keys and third-party origins the browser contacts, see [browser-storage-and-third-parties.md](privacy/browser-storage-and-third-parties.md).

## Personal data

| Table and columns                                                                                                                                   | What and why                                                                   | Kept until                                                     |
| --------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------ | -------------------------------------------------------------- |
| `users`: `first_name`, `last_name`, `email`, `username`, `email_set_at`, `username_set_at`, `last_login_at`, `last_login_ip`, `locale`, `timezone`, password and two-factor secrets (hashed or encrypted) | The dashboard account and its sign-in                                          | Erasure (anonymised, soft-deleted tombstone)                   |
| `sessions`: `user_id`, `ip_address`, `user_agent`                                                                                                   | Signed-in sessions, listed in Settings → Sessions                              | Session lifetime, or erasure                                   |
| `password_reset_tokens`: `email`                                                                                                                    | A pending password reset                                                       | 60 minutes, or erasure                                         |
| `passkeys`                                                                                                                                          | Passkey credentials and their names                                            | Erasure (deleted)                                              |
| `web_push_subscriptions`: `label`, `endpoint`, `p256dh`, `auth`, `endpoint_hash`, `last_success_at` | A phone or browser the person registered for notifications: its name, the address and keys that a push service gave it (encrypted), a keyed hash of the address, and the last delivery | Until the person removes it or signs out on it, a push service reports it gone, the sessions or factors of the account are revoked or reset, or erasure |
| `access_step_up_states`, `user_recovery_code_generations` | Encrypted identity confirmation state under a keyed account hash, and the version of the account's recovery codes | Minutes to one session lifetime (`access:prune-step-up`), or erasure |
| `organisation_invitations`: `email` | Lets the invitee accept a membership invitation | Account erasure, or invitation removal |
| `notifications`                                                                                                                                     | In-app notifications                                                           | 30 days (`instituta:prune-notifications`), or erasure          |
| `principals`: `name`; `grants`                                                                                                                      | The person's identity in each organisation and their brain access              | Anonymised and deactivated at erasure                          |
| `api_keys`: `name`, `last_used_ip`, `created_by`                                                                                                    | Keys agents use on the person's behalf                                         | Revoked and renamed at erasure, with the usage IP cleared      |
| `oauth_access_tokens`, `oauth_auth_codes`: `user_id`, `client_id`, `scopes`; `oauth_refresh_tokens` | Which AI clients act for the person over MCP, and with what access. Only token IDs are stored | 30 days after the row expires (`instituta:prune-oauth-tokens`), or erasure. An access token stays while a refresh token of it is kept |
| `oauth_grant_bindings`, `oauth_auth_code_exchanges`, `oauth_pending_revocations`: `user_identifier`, `principal_id`, `organisation_id` | Tie each token to the approval it came from, so that disconnecting an AI client ends all its tokens | Bindings: 90 days after they are revoked or expire. Exchanges: until the code expires or the approval is revoked. Pending revocations: until completed. Erasure deletes them |
| `oauth_consent_records`: `user_identifier`, `principal_id`, client name, redirect address, scopes, decision, `locale`, `ip_address`, `user_agent`, `correlation_id` | Evidence of who allowed or refused an AI client, and what the page showed | A refusal: 90 days. An approval: while it is active, then 90 days. Erasure removes the personal values and keeps the decision for up to 90 days |
| `oauth_clients`: `name`, `redirect_uris`; `oauth_client_metadata`: `contacts`, addresses, `metadata_document` | What an AI client said about itself when it registered. Free input that can name a person, such as a developer's email address | Never approved: 24 hours. Approved: no time limit, unless the client is revoked, then 90 days. Not tied to an account, so erasure and export leave these rows out |
| `source_connections`: `name`, `authority`, `auth_options_ciphertext` (Git username), `access_token_ciphertext`, `secret_hint`, `created_by`, `last_used_at`, `access_expires_at` | Authenticate organisation Git fetches and permitted pushes against the configured host | Until the connection is revoked or removed during organisation cleanup |
| `connector_channels`: `organisation_id`, `source_id`, `verification_config_ciphertext` | Authenticate incoming push webhooks for a registered source | The verifier is replaced on rotation or removed when the webhook is disabled or the source is removed |
| `proposal_batches`: `source_id`, `proposed_by_principal_id`, `api_key_id`, `request_id`, `status`, `expires_at`, `submitted_at` | Group proposals, attribute submissions and recognise authorised retries | Until source removal or erasure. Unfinished batches expire when the actor or key is revoked or the key disappears; actor attribution is cleared at user erasure |
| `proposals`, `gap_reports`, `context_freezes`                                                                                                       | Changes, gaps and freezes the person (or their agents) proposed or decided     | The organisation's lifetime; the author is a principal         |
| `gap_triages` | An agent's last result for a gap: outcome, one line on what is missing, a person or role who could answer, and the acting principal, key and creator | Deleted with the gap report. A later result replaces it. References to a person are cleared when their record is removed |
| `proposal_citations` | Item, revision, section and quote behind a gap draft | Deleted with the proposal or the cited item. The quote of a native draft is cleared when a person decides it |
| `evidence_dependencies` | Identifiers of the items a gap draft cites and of the item it published, used to keep the audience of the sources | Kept after the items are removed, for the organisation's lifetime. No text or names |
| `gap_resolutions` | The client's random retry UUID, a keyed digest of its request, and the gap and proposal references | Deleted when the API key is revoked or deleted, or its owner deactivated or erased. Not exported |
| `mcp_admin_changes` | For an admin change over MCP: the client's random retry UUID, a keyed digest of its request and the ID of a created client, product or area. No name or value | Deleted when the API key is revoked or deleted, or its owner deactivated or erased. Not exported |
| `review_decision_sets`, `review_decision_entries` | Decisions an agent prepared for a person, or that the person selected under Review: the person, the key, proposal and gap references, the choice, an optional note, whether the agent marked a lesson as removing a check, a digest of the content and the result | Finished and unconfirmed sets are eligible for pruning 30 days after the link expires. An entry is deleted with its proposal or gap, and a set with the person's account. The retry key is cleared when the API key is revoked, deleted or erased |
| `review_decision_sets.confirmation` (encrypted) | The reviewer’s confirmed selection and lesson explanations while the queue processes the decisions. Only the set ID goes into the job payload. The reviewer's export includes the pending choices and explanations | Cleared when the worker finishes or finds the list stale. Deleted with the reviewer's account |
| `review_decision_entries`: `kind`, `payload` (encrypted) | An admin change an agent prepared: the email address and roles of an invitation, the person and roles of a role change, or the permissions or retention values | Deleted when the set is confirmed or outdated, or usually within a minute after it expires (30 minutes). On MySQL and MariaDB, the sweep clears locked entries on a later run. An invitation is also deleted when the person with that address is erased. The export shows only the kind, because the details can name someone else |
| `agent_lessons` | Situation, observed result, takeaway, outcome, activity, proposal and scope references, pinned task record IDs, reviewer, approval time and rationale, and expiry | Deleted on rejection, approved withdrawal, submitter or reviewer erasure, or erasure of the parent source or scope. Expiry ends recall eligibility |
| `item_sections`, `section_embeddings` (lesson pilot) | When lesson recall embeddings are enabled and a valid floor is set, a vector of the reviewed situation and takeaway, their revision-bound hash and the model version. | Deleted with the lesson, its item or its reviewed revision, including during account erasure and restore quarantine. Expiry ends recall eligibility. |
| `agent_lesson_draft_buckets` | Organisation and key IDs, remaining credits, and refill time | Deleted on issuer erasure, or with the key or organisation |
| `agent_lesson_occurrences` | Lesson, the item ID of the task record cited with a draft, whether the text came from it, the day, the opaque context session if sent, and a keyed hash of the lesson and the key's issuer | Deleted with the lesson or the task record. The session reference is cleared when the session expires, the hash when the issuer is erased |
| `agent_lesson_outcomes` | Lesson, the item ID of the task record, whether the mistake returned, the lesson caused a new one, helped, was applied or did not help, whether the lesson had been delivered, the day, the opaque context session, and the same kind of keyed hash | Deleted with the lesson or the task record. The session reference is cleared when the session expires, the hash when the issuer is erased |
| `agent_lesson_session_outcomes` | An outcome reported without a task record: lesson, a keyed hash of the lesson and the context session (never the session ID itself), the outcome, whether the lesson had been delivered, the day, the opaque context session while it lasts, and the keyed hash of the key's issuer | Deleted with the lesson, or when the same session reports the task record. The session reference is cleared when the session expires, the issuer hash when the issuer is erased |
| `agent_lesson_session_records` | Lesson, the same keyed hash of the session, and the item ID of the task record that session reported | Deleted with the lesson or the task record |
| `agent_lesson_endings` | How a lesson was closed, the linked rule or corrected entry, the cases and the better result as item IDs, the reviewer (none when a synced rule closed it), time and note | Deleted with the lesson. Reviewer and note are cleared when the reviewer is erased |
| `agent_lesson_submissions` | Proposal and time of a draft from a signal. For a report counted on an existing draft also the API key, its retry key and a keyed hash of the request | Deleted with the proposal, on lesson account erasure or during restore quarantine. Retry rows are deleted when the API key is revoked, deleted or erased |
| `agent_lesson_review_times` | Product, draft source, whether similar drafts were shown, decision, duration and date | Deleted with the product |
| `agent_lesson_deliveries` | Lesson, opaque context session, product, activity and delivery time | Deleted with the lesson, product or session. Sessions expire after 30 days by default. |
| `proposals`, `gap_reports`: `idempotency_key`, `idempotency_fingerprint`                                                                                | The client's random retry UUID and a SHA-256 of its request (#379); no request content | Cleared when the API key is revoked or deleted, or its owner (at any depth) deactivated or erased; otherwise the row's lifetime. Not exported: neither holds personal data |
| Uploaded documents | Only the text, stored like any native proposal and revision. The file name becomes the title and path. The uploaded file is deleted before the request ends, also when it is refused | As native items: the revision history, until the item, source or scope is erased |
| `connector_deliveries` of the managed upload channel | One row per uploaded file: a hash of the browser's request ID, a hash of the person's principal and scope, the state, the outcome and the proposal. No name or text | 30 days (`purge_after`), and deleted with the native source |
| `proposals.ingest_metadata`, `item_revisions.metadata.ingest` | Envelope version, delivery, format, size in bytes and extractor of an uploaded document. No name or text | As the proposal and revision |
| `proposals`: `replay_hash` | A keyed hash of an open native create sent with an API key, so a retry finds it. No readable content | Cleared when the draft is published, rejected or withdrawn, and when the API key is revoked, deleted or erased |
| `contract_calls` | Which brain tools or endpoints a principal or key called, and when. For context, search and read calls also the session, the product, a fixed client label such as `claude`, the lesson activity, the returned item IDs, keyed hashes of returned sections and up to 100 deferred item IDs in a context call. Structured MCP reads also record the estimated tokens sent to agents, omission and repeat counts where measured, whether there was a session, and the release and visibility ceiling | 13 months, once counted (`instituta:prune-brain-stats`) |
| `jobs.payload`, `failed_jobs.payload` for `RecordContractReadAuditJob` | The same read audit fields, encrypted until the worker can write the audit. Replay clears references to deleted parents and honours client erasure | Removed when replay succeeds. Failed jobs stay 7 days for operator retry (`queue:prune-failed --hours=168`) |
| `brain_call_days`, `brain_item_days` | Daily totals by product, client label, activity, item and hashed section, including counts of deferred context items. They hold no person, principal, key, session or text | 25 months, or erasure of the client or deletion of the item |
| `brain_response_days` | Daily response-size histogram frequencies, content counts and release markers by tool, scope and visibility. No person, principal, key, session ID, item ID or response text | 25 months, or erasure of the client |
| `brain_client_type_groups` | For each client label whether the Value page may show it. The daily job counts distinct people over 30 days and stores only the outcome, never a person or a number | Replaced daily, erasure of a client or of the organisation |
| `agent_sessions` | When a key pinned a vault snapshot, scoped to that key, and the product and activity selected in the opening MCP context | 30 days by default (`instituta:prune-vault-history`) |
| `model_has_roles`, `user_group_user`                                                                                                                | Roles and group memberships                                                    | Erasure (cascade with the account)                             |
| `activity_log`: `causer_*`, `subject_*`, `properties`, `attribute_changes`                                                                          | The audit trail of changes and sign-ins                                        | Maximum age in the general settings, with a 365-day minimum. Security audit records are kept for at least 730 days. The newest 2,000 entries of each log (configurable) and entries under a legal hold are kept longer. Kept entries lose the IP address, user agent and sign-in identifier once past the longer of the maximum age and 730 days, except under a legal hold. Scrubbed at erasure. |
| `erasure_requests`: `subject` (encrypted) | Account, principal and key IDs, email, username and name of an erased person, to finish the erasure of their activity | Cleared when the erasure completes: normally minutes, with a legal hold until the last hold has ended. The case ID, dates and counts stay |
| `users.erasure_pending_at` | When an account was deleted whose activity is still being erased | Cleared when the erasure completes |
| `activity_log.properties.identifier_hash` | Keyed hash of the email or username typed at a failed sign-in. Entries from before December 2026 hold the typed value | As the security activity log, at least 730 days. The purge removes it from entries that are kept past the longer of the maximum age and 730 days. It is pseudonymous: the application can match it to an address with `APP_KEY`. Account erasure leaves it in place |
| `agent_conversations`, `agent_conversation_messages`, `agent_conversation_contexts`                                                                                                | Assistant chats stored by releases before 1.0, per organisation. The assistant no longer writes here | Erasure, user deletion, or configured inactivity retention                             |

Instituta stores no assistant conversation: each question is answered on its own, and the questions and answers of a page view stay in the browser. The audit entries carry only the organisation, the provider, the model and token counts. Chats stored by earlier releases stay in the conversation tables, are part of the personal export and are deleted by erasure, user deletion or the retention below; nobody can reopen or continue them. Older prompt previews are scrubbed during user erasure. Set `AI_CONVERSATIONS_RETENTION_DAYS` to a positive integer to enable the package's daily prune.

**AI client connections.** `MCP_OAUTH_REVOKED_RETENTION_DAYS` changes the 90 days in the table and `MCP_OAUTH_UNUSED_CLIENT_RETENTION_HOURS` the 24 hours. Instituta has no screen that deletes a client. If a request concerns a value that a client registered, delete the client's row from `oauth_clients`. The hourly `mcp-oauth:prune-unused-clients` task then deletes its metadata, tokens and codes, and the client has to register and be approved again.

**Usage totals.** Instituta counts brain calls to show whether the brain is used. The totals describe work, never people. In a very small organisation, or for a product with one person, a colleague may still guess whose work a number describes. A breakdown by client label must combine groups of fewer than three people before anyone sees it. No page or tool shows these totals yet.

### Outbound destinations

The assistant provider receives questions and brain excerpts when the
operator configures it for the instance (`AI_ASSISTANT_PROVIDER` with its URL or key) and turns the
assistant on (Settings → AI → Models). Without a configured provider the assistant is off,
whatever the switch says. There are no per-organisation keys. Each question goes to the provider alone, without earlier
questions or answers. Requests to OpenAI and Azure OpenAI are sent with `store: false`, so no
response state is kept there for later turns. What the provider still logs or retains, for abuse
monitoring for example, depends on the provider and the operator's contract with it. An authenticated Git operation sends its
Git credential to the allowlisted remote host. Incoming source webhooks present a signature that
Instituta checks against the stored verifier. The verifier is shared with the sender when the
operator sets up that route. Git credentials, push verifiers and their ciphertext are excluded from
personal-data exports.

The embedding endpoint defaults to a local OpenAI-compatible server. Its data flows depend on two independent switches:

| Switch | Text sent to the embedding endpoint |
| --- | --- |
| `AI_LESSON_RECALL_ENABLED=true` with a valid `AI_LESSON_RECALL_COSINE_FLOOR` | On approval and backfill, the reviewed **situation** and **takeaway**, joined with a blank line. On a live task opening without a focus, the `Task keywords:` prefix and up to 32 distinct lowercase letter-only words of 2–32 characters from `q`, in their original order, after stop-word filtering, privacy screening and stripping the standard dispatcher footer. The query requires a product with recall enabled and stored lesson vectors. |
| `AI_EMBEDDINGS_ENABLED=true` | During section indexing, each document section's trimmed heading and body, joined with a blank line. Personal-data-consented items and lesson vector rows are excluded. When semantic section search prepares a query, the endpoint receives the original query text from the live search, context or similar-search call. If both switches are enabled, a context opening that already embeds this query can reuse the vector for lesson recall. |

Drafts, lesson evidence, the reviewed observation, and `lesson_focus` stay local. The assistant has a separate switch. Both embedding switches default to off.

When a person registers a phone, notifications go through the push service of the browser maker:
Google (`fcm.googleapis.com`), Apple (`push.apple.com`), Mozilla (`push.services.mozilla.com`) or
Microsoft (`notify.windows.com`). It sees a technical address, the time and size of a message and
the address of the server. The text is encrypted for the phone. It says how many decisions wait and
a short reference, and contains no content from the brain, name or email address. Nothing is sent before a person registers a phone.
Have I Been Pwned (`api.pwnedpasswords.com`) is contacted only when an admin turns on **Reject
passwords found in known data breaches** in Settings → Authentication & security. It then receives
the first five characters of a new password's SHA-1 hash (k-anonymity range request, padded),
never the password, the full hash or the account.

Lesson occurrences can also hold case-level pinned revisions and a reported signal. Approved lessons retain a digest of the case evidence reviewed. Changed or erased case evidence invalidates the approval. Recall checks the recipient’s access to the lesson’s own evidence and origin task.

## Records of processing

The GDPR Art. 30 record the operator, as controller, copies into their own. Instituta describes
what the product does; the operator adds their organisation, contact, legal-basis decision and any
transfer outside the EEA that their hosting or AI provider causes.

| Processing activity              | Purpose                                              | Legal basis (Art. 6)                                | People and data                                                                        | Recipients                              | Retention                                                                                  |
| -------------------------------- | ---------------------------------------------------- | --------------------------------------------------- | -------------------------------------------------------------------------------------- | --------------------------------------- | ------------------------------------------------------------------------------------------ |
| Accounts and sign-in             | Let staff use the dashboard securely                 | Contract or legitimate interest (operator's choice) | Staff: name, email, username, password hash, 2FA, passkeys, sessions, last sign-in IP  | None                                    | Until erasure; sessions as in the table above                                              |
| Brain access and authorship      | Decide who reads and changes the brain, and who did  | Legitimate interest (Art. 6(1)(f))                  | Staff: principals, grants, API keys, proposals, gap reports, freezes, contract calls   | None                                    | The organisation's lifetime; contract calls 13 months; keys revoked at erasure                                       |
| Approved repository ingestion   | Make authorised source material available to staff   | The controller determines its legal basis           | People named in source files: emails, phone numbers, IBANs and postal addresses       | People granted Restricted access        | Live index until source removal or the next sync after approval is withdrawn; retained history and attachments until their purge or source erasure |
| Audit trail (`activity_log`)     | Accountability and security investigation            | Legitimate interest (Art. 6(1)(f))                  | Staff: actions, sign-in attempts                                                       | None                                    | At least 365 days for general activity and 730 days for security activity; the newest entries of each log longer, without visitor details once past the longer of the maximum age and 730 days; legal holds unchanged until they end                                               |
| AI assistant                     | Answer questions about the brain                     | Legitimate interest or consent (operator's choice)  | Staff: questions typed into the assistant                                              | The AI provider the operator configures | Not stored by Instituta (provider retention per the operator's contract); chats stored before 1.0 until user deletion, erasure, or configured inactivity retention       |
| Phone notifications | Tell a person that something waits for them | Consent (the person registers the phone) | Staff: name of the phone, push address and keys, last delivery | The push service of the browser maker | Until removed, signed out or erased |
| Personal data export and erasure | Answer GDPR access, portability and erasure requests | Legal obligation (Art. 6(1)(c))                     | Staff: everything above                                                                | The person who asked                    | The `personal_data.exported` audit entry follows the audit retention                       |

## Privacy by default

Deactivating an account or replacing its password revokes its browser sessions and remember-me token. A password change from Settings keeps the browser that made the change.

Deactivating an account permanently revokes the API keys the person and their agents own, as well as the person's connected MCP apps. Instituta keeps revocation records for audit. The person creates new keys and authorizes apps again after reactivation.

Out of the box (Art. 25):

- **Off until the operator turns it on:** the AI assistant, registration, API or MCP writes to
  the brain, and the Have I Been Pwned password check.
- **Optional fields:** last name, username, passkeys and two-factor authentication.
- **Retention:** the data retention setting governs general activity, with a 365-day minimum. Security activity is kept for the longer of that setting or 730 days. The newest entries of each log are kept past these ages, without their IP address, user agent and sign-in identifier once older than both the maximum age and 730 days; set **Latest entries kept per log** to `0` to turn that off. Notifications are pruned
  after 30 days and password resets expire on their own.
- **Nothing leaves the server unless configured:** no telemetry; only the AI provider, the
  source remotes, the push services of registered phones and, when turned on, Have I Been Pwned
  are contacted.

## Personal data in imported repositories

The source scanner recognises emails, phone numbers, IBANs and postal addresses in supported text. Files with detected personal data are skipped by default. In **Settings → Repositories**, an authorised operator can approve an individual source after [confirming their identity](identity-confirmation.md). Organisation owners have the permission by default. Administrators can be granted it explicitly. Detected secrets always cause a skip. The audit trail records the actor, time, source and both settings.

The scanner checks the entries of ZIP, Office and OpenDocument archives within size and entry limits. Legacy binary Office files and archives with unsupported binary entries are skipped. The scanner can inspect embedded image metadata such as PNG text chunks.

The brain stores approved content in its item, section, table, search and revision records. It stores copies of protected attachments on the private files disk under their source. Only people whose grants include Restricted visibility can read these records while the approval is current. The assistant, embedding providers and API/MCP agents receive none of this imported content. Disabling approval hides live and historical records immediately. The next sync removes affected items from the live index.

Local folder syncs keep a private filesystem copy of the latest successfully prepared tree, including inputs that screening excludes from the index. The copy is used only to rebuild the next sync workspace. It is replaced on a successful sync and deleted when the source moves, its personal data approval is revoked, or the source is removed or erased during client offboarding.

App-managed client exports are stored on the configured private files disk. A daily purge removes them seven days after export or erasure, whichever is later. Download any copy you need before it expires. An explicit CLI destination is an operator-managed copy. See the [data threat model](threat-model-data.md).

The client offboarding export includes protected items, retained protected revisions and their attachments when the operator has access to the full client scope. An offboarding key that cannot read protected content receives counts of omitted items and revisions and must use the authorised web export. Erasure checks the exported index and attachments against the data it would delete. Client offboarding and source removal erase the index, revisions and private attachment copies. Client offboarding also deletes the gap reports of the client and its products, those of the organisation that name one of the client's items, and the results agents recorded for them. The export does not include them. Source content can refer to people who have no Instituta account. The operator uses the source and client controls to fulfil requests about imported files and handles upstream copies separately.

## Export

A signed-in person downloads their own data from **Settings → Profile → Export my data** (the
password is asked again, at most 5 exports an hour, sent `Cache-Control: no-store`). For a person
who cannot sign in, the operator runs
`php artisan instituta:export-personal-data <email or public id> > export.json` with
`INSTITUTA_API_KEY` set to their active instance super-admin's owner-equivalent credential. Both write one
`personal_data.exported` audit entry (who asked, and `profile` or `cli`), never the content. The
file is the answer; nothing is emailed.

The format is one JSON document, UTF-8, built by `PersonalDataExportService`, the read-only twin
of the erasure (`DeleteUserAction`). The document includes Instituta's tables and incorporates
the subject's resource grants from Laravel Access under `packages.instituta.grants`.
Laravel Settings exports the subject's own setting rows and references to other settings they
last changed. References include the setting key and modification time. Secret values are redacted.

```json
{"product": "instituta", "exported_at": "<RFC 3339 UTC>", "packages": {
  "instituta": {"<table>": {"basis": "provided|observed", "rows": [{…}]}}
}}
```

Each store has a `basis`, and a row may carry its own that overrides it:

- **`provided`** is what the person gave (profile fields, passkey names, API key names and
  scopes, proposals, submitted lesson prose, gap reports, freeze reasons, their messages to the assistant). It serves
  **portability** (Art. 20) as well as access.
- **`observed`** is what Instituta recorded about them (sign-ins, failed sign-ins since the account got
  its current email or username, sessions, IP addresses,
  principals, grants, roles, contract calls, audit rows). It serves **access** (Art. 15) only.

A person who belongs to several organisations has one principal in each: the export covers every
organisation, and in each one everything the person's principals, and the agent principals they
own, created.

Lesson records are stored separately from proposal bodies. The submitter's personal export includes the retained lesson prose, outcome kind, activity and the proposal reference under `agent_lessons`. The approver’s export includes their review time and rationale under `agent_lesson_reviews`. Submissions should describe the process and omit names and personal details.

Lesson review times measure reviewer effort per product. A row has no lesson, proposal, reviewer or time of day, and the report has no breakdown by person. The start time of an open review is kept in the reviewer's own browser session until the decision. In a product with one reviewer, the product figure describes that person's work. Someone with database access could also compare the date with the review audit when a product had a single review that day.

The keyed hash in lesson occurrences and outcomes serves one check: whether the cases of one lesson come from at least two people. It is pseudonymous personal data. It differs for each lesson, so it cannot count one person's cases across lessons without `APP_KEY`, and no page, export or command shows it. The personal export states neither the hash nor the cases a person's keys reported. A reviewer's export lists the lessons they closed under `agent_lesson_endings`.

Lesson delivery metadata supports aggregate effectiveness measures by product and activity. It contains no prose, task or error text, account identifier or credential identifier. Instituta does not produce per-person error statistics. The opaque session reference exists for deduplication and follows session retention. Removing a lesson also removes its delivery rows. User erasure removes lesson payloads, occurrences, submissions and deliveries linked to an erased lesson. It also removes retry receipts linked to the erased account’s keys. The neutral native citation shell and restricted audit history follow their ordinary retention. The erasure flow anonymises account attribution. Supporting task records have their own permissions and retention. Lesson approvals in restored backups require quarantine before service resumes. See the [backup runbook](runbooks/backup.md#restore).

`item_revisions` includes the revision reference and the subject's submitted edits when a source sync verifies that a proposal was incorporated. Unchanged text from other contributors stays in the organisation's corpus. Git author claims alone do not establish an Instituta account's authorship.

Historical revision content is removed with an erased source. The revision word index (`revision_search_terms` and `revision_search_marks`) holds the distinct words of each revision for pinned search and is deleted with its revision. Vault labels and source commit identifiers may remain for change-feed continuity. The labels are organisation-wide and their sequence can reveal that indexing occurred.

Left out, and why:

- **Secrets and internal digests:** password hash, two-factor secret and recovery codes, the
  remember token, session ids and payloads, password reset and API key hashes, passkey
  credentials, and the address and keys of a registered phone. A secret the person set appears only as a presence row
  (`{"field": "password", "value": null, "is_secret": true}`).
- **Other people's data:** a record the person only acted on for somebody else (a gap report they
  decided, a key they issued for another principal) is a reference: which record, which
  organisation, what they did, when. Audit rows are references too: the event and the record,
  never the properties, which can hold another person's values.
- **Caches:** never read; their counters are short-lived.

An export fails as a whole when any part of it fails: a partial document is never handed out and
no audit entry is written.

## Erasure

After upgrading an installation that previously erased accounts, run `php artisan instituta:backfill-account-erasure` to remove residual passkeys, invitations linked by retained acceptance audit entries, API key IPs, and lesson payloads and deliveries linked to erased submitters, issuers or reviewers. It is safe to rerun the command.

Deleting a user (Users → Delete, or Profile → Delete account) runs `DeleteUserAction`: the account
becomes an anonymised, soft-deleted tombstone; principals are detached, deactivated and renamed;
their keys are revoked and renamed; sessions, notifications, password resets and assistant
conversations are deleted. All of this happens at once.

A queued job then replaces personal fields in activity entries linked to the account with `erased`,
500 entries at a time. In free text, the account's search keys are its verified email, recorded sign-in IP
and public UUIDs. Names and usernames in narrative text may remain. From the moment of the deletion,
the Activity page, its search and export, the Dashboard and the personal data export of other people
show these entries as erased. Until the job finishes, the
database still holds the original values, `users.erasure_pending_at` is set and `erasure_requests`
holds what the job needs, encrypted. 100,000 entries took about 90
seconds in a local test. An interrupted job continues after the last saved batch, and an hourly task
restarts one that was lost or failed. Erasure therefore needs a running queue worker and scheduler.

Each batch writes a signed record of its entries, which keeps the log verifiable. At the end an
`erasure.completed` entry records the case ID and the number of entries, without naming the person.
`audit:verify` can report a missing record for an entry that is erased while it runs: run it again
when no request in `erasure_requests` has the status `running`.

Entries under a legal hold stay unchanged in the database and show as erased. The request then stays open, and the hourly task scrubs
each entry after its hold ends.

A request with the error code `snapshot_unreadable` was encrypted with an application key that is no
longer configured. Its entries cannot be told apart, so until then the activity of every deleted account and every
deactivated person or agent shows as erased. A critical log entry reports it. Add that key to `APP_PREVIOUS_KEYS`, then clear `last_error_code` of the request.
The hourly task continues it.
Laravel Settings removes the person's own setting rows and clears their author reference from settings other people use.
Native batch attribution is cleared for the person and their agents. Batch rows stay with their source until source removal or erasure.
