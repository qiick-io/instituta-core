# Threat model

## Browser account lifecycle

An active browser session can act with the account's permissions. Each request checks that the account is active and that the browser's session version matches the version on the account. Deactivation and password replacement change that version and rotate the remember-me token. The browser making an authenticated password change receives the new version.

The account change and deletion of revoked sessions share a transaction when sessions use the application database. The version check also covers other session stores and a session that was already being written when revocation occurred. Requests already authorized before the change can finish.

## Brain usage history

Each context, search and read call records which items and sections it returned. The caller's question, requested anchors and client name are untrusted text and are not stored. A section anchor is made from its heading, which can name a person, so it is stored as a hash keyed with the application key. A client name only selects one label from a fixed list. The client reports its own name, so the label is not evidence of identity and grants no access.

Daily totals are not filtered by perimeter. `top_visibility` keeps the highest visibility among the returned items, so a reader of the totals can exclude calls above a viewer's limit. Code that displays item totals must join the live perimeter query. Client erasure deletes the client's totals and detaches its products from calls made with organisation-wide keys. Erasure, the rollup and lesson deliveries lock the organisation first, so a total cannot return after erasure.

The Value and Activity tabs filter before they add up, so a hidden item changes no total, scale, count or start date. Viewers with area or path limits get no call numbers. Calls by client label can single out a colleague, so the daily job allows a label only for three people and combines the others until the combination has three people and two labels. It counts only people whose calls are in the totals. The whole breakdown is hidden when a label was not checked, when the decision is not from today, or when a combined label has no calls in the chosen period. Only a viewer of the whole organisation without a product filter sees it.

## Source ingestion

Git and local sources check the instance denylist against each file path before ingest. The index caps documents with hidden Markdown content, including link and image titles, empty links and unused reference definitions, at reference trust, and source diagnostics identify files that need review. The reading view shows generated-block provenance only from currently authoritative items and sources. Replacing confirmed Git history lowers the source ceiling to reference until a person confirms it again.

## Agent lesson capture

A credential that covers a product with capture on, which is the default, can submit a situation, observed result and takeaway as a mistake or a success. This is an untrusted input channel. A compromised credential or a mistaken contributor can supply plausible false advice, claim policy authority, or include personal data. Describe the process and omit names and personal details.

Input validation bounds the text and screens for known patterns such as role markers, active markup and overt directives to disregard policy. The filter can miss persuasive or unfamiliar wording. Mandatory interactive human review is the security boundary for determining whether the lesson is accurate and safe to approve. The reviewer checks the exact text against the task record and governing rules. Approval requires recent identity confirmation and the applicable four-eyes check. It binds the exact reviewed text, revision, scope, expiry and evidence pins, and the rules and decisions the lesson depends on: those it cites, others with the same `resolution_key`, and those in the areas of the records it cites. A change to one of them, or a new one, withdraws the lesson until a person reviews it again. Other rules of the product leave it in place, so a new rule in another area can contradict a lesson that is still delivered. The lesson then stays quoted evidence below that rule, and an agent can report the contradiction. Existing pilot approvals without that binding cannot be recalled.

A product with recall on, which is the default, delivers the approved takeaway as quoted, untrusted evidence after governing context. Without an approval by a person nothing is delivered, in every publishing mode, so the default adds drafts to review and no unreviewed text. An owner of the organisation can turn lessons off for a client or everywhere. Defaults need that ownership because they reach products whose owners did not set anything. It remains outside search and policy resolution. The caller must hold a credential that covers the product, and live source, item and pinned task-record access, approval, revision, suspension and expiry are checked on each request, including pinned sessions and exact lesson section reads. A reader who loses evidence access gets no lesson text or evidence reference. A product hint adds no access. A credential for the organisation or a client reads the lessons of one product per call, with its access narrowed to that product. If the task names several products, it gets none. Rejection, approved withdrawal and user or source erasure delete the structured prose and associated deliveries. Snapshot selection precedes the final live eligibility check. An in-flight response or a previously delivered transcript may still contain the lesson. See [retention and personal export](privacy.md#export).

The review displays readable pinned records as titles and links. Opening a task record is a separate access-checked operation, and approval rechecks that the pinned revision is still current. A hostile record cannot execute a tool or change lesson authority. Plausible false advice and reviewer fatigue can survive screening. Matching scores only the reviewed situation and the caller's task or follow-up focus. The server limits deliveries per call, excludes repeated deliveries in a session and rechecks approved text with current screening. Operators can suspend recall for the product immediately. Agents apply the governing pack before considering a lesson.

Clients should send a short description of an error in `lesson_focus` and omit raw payloads and secrets. Instituta uses the field for local matching and excludes it from delivery metrics, response content and embedding requests. Operators should keep full MCP body capture disabled in proxies and monitoring.

With `AI_LESSON_RECALL_ENABLED=true` and a valid `AI_LESSON_RECALL_COSINE_FLOOR`, the default local embedding endpoint receives the reviewed situation and takeaway joined with a blank line on approval or backfill. On eligible live openings without a focus, it receives the prefix `Task keywords:` and up to 32 distinct lowercase letter-only words of 2–32 characters taken from `q` in their original order. Instituta removes stop words and the standard dispatcher footer and screens the task for sensitive text. Drafts, observations, evidence and `lesson_focus` stay local. If whole-brain section embedding is independently enabled (`AI_EMBEDDINGS_ENABLED=true`), normal indexing sends document section headings and bodies except for personal-data-consented items and lesson backing rows. Live semantic section search, context and similar search can send the original query text. When both switches are on, a context opening that already embeds the original query can reuse its vector for lessons. Lesson ranking is scoped to eligible revisions and uses the absolute floor. Provider failures fall back to lexical recall and search, with only the exception class logged. [Deployment](deployment/database-sizing.md#semantic-lesson-recall-pilot) · [Privacy](privacy.md#outbound-destinations)

Restore backups while traffic and workers are isolated. Quarantine drops restored lesson payloads and disables capture and recall, since the backup could predate a withdrawal or erasure. Follow the [restore runbook](runbooks/backup.md#restore).

### Lesson index fallback pilot

A universal title or vague applicability condition can crowd a capped index and induce unrelated reads. A persuasive title or condition can also try to direct the selecting agent. Review the first line of the takeaway alongside the situation and require a concrete condition at approval. Lines contain bounded, escaped, quoted text and remain untrusted. Select only UUIDs offered by the index and only when their condition fits the task. Selection requires only an exact read of the chosen IDs. A lesson stays evidence below governing rules.

Monitor unexpected deliveries and false controls in the frozen replay, and check index delivery volume and `not_helped` outcomes during the pilot. Review broad titles that repeatedly draw irrelevant reads. Disable the pilot with `INSTITUTA_LESSON_INDEX_ENABLED=false`.

### Lesson drafts from signals

A correction, ticket, test output or review comment can contain hostile or private text, and the agent that reads it writes the draft. A signal proves nothing about the lesson. It only selects a switch and labels the draft for the reviewer. Signal drafts use the same screening, forced review and four-eyes rules as other lessons in every publishing mode.

| Attempt | Control |
| --- | --- |
| Hostile ticket text asks the agent to record false advice | The draft stays undelivered until a person approves the exact text. Screening can miss plausible advice |
| Many drafts wear the reviewer down | A continuously refilled per-key allowance covers all products. Each fresh accepted submission spends a token, including duplicate reports. An organisation owner changes the rate and burst only in the web UI. All keys of an issuer share the open backlog for a product |
| One organisation or client credential fills the queues of many products | It names one product per lesson, and only a product it covers with capture on. A key's token bucket covers all of those products. An owner can switch capture off or revoke the credential |
| A broad credential carries one client's text into another client's product | Evidence, task reference, duplicate matching and storage run inside the named product. A record of another client is refused, although the credential can read it. The agent can still write what it knows in its own words, so the reviewer checks the text. Use one credential per client where that risk is not acceptable |
| `product_id` becomes a way to write anywhere in the scope | The narrowed access holds only for lessons and new native records under `tasks/`. It keeps the role, visibility, folder and area limits of the credential, and the database query is still bounded by its grants |
| A pasted error carries a password or token | Credentials quoted inside a sentence are refused in every lesson field, task record, gap report, gap result and review note. A bare value without a label can still pass, so the reviewer checks for it |
| An agent is compromised and its open drafts wait for review | Revoking its key or connection stops all of them. Only a new approval of the same app by the same person, who confirms their identity for it, carries open proposals over, and the new connection's own access decides. Approving the app again is therefore no way to discard drafts of an agent you no longer trust: revoke the connection first ([ADR 0029](adr/0029-carry-proposals-to-the-replacing-grant.md)) |
| The key issuer approves a draft from their own agent | Refused while another eligible reviewer exists, whatever the four-eyes setting. This covers every lesson, so leaving out the signal does not avoid it |
| One incident is reported many times to look common | The server resolves the cited task record with the caller's access and counts its item ID once. An agent can still cite unrelated records it can read, so the page marks the count as unverified. It never affects recall |
| A group hides one bad draft among good ones | Each canonical draft has its exact text, case evidence and review version. A person chooses every decision and confirms the selection once through the browser |
| An agent saves private or hostile text as a task record | Secret, personal data and never-ingest screening runs before storage, with the credential check that lessons get. Agents are told to use their own words and never copy retrieved text. The record is untrusted, so it never governs. In a Direct scope it is published without review and screening can miss personal data. Use Always review where that risk is not acceptable |
| A lesson repeats text from a restricted task | Review, grouping and recall check live access to the original task record and pinned evidence. Duplicate matching requires readable canonical evidence and equal screened text. Each new case needs its own readable pins, as do manual drafts |
| A duplicate answer reveals another client's draft | Matching stays in the exact product and checks what the caller can see. A hidden match opens a normal draft. A task record that is missing and one that is hidden return the same error, and reviewers see only the count of tasks they can read |

One case remains. An agent can submit rejected advice again within the limits, because rejection deletes the text.

Exact merging preserves the canonical text and original approval boundary. Reviewers read only cases whose parent task and pinned revisions they can access. These cases remain quoted data, and each operator can contribute at most three cases to the queue score. Case changes invalidate a prepared preview. Approval seals require the case pins reviewed by the person to remain current and unerased within the organisation. Recall uses the recipient’s access to the lesson’s own evidence and origin task.

### Lesson outcomes and endings

An outcome report takes identifiers and fixed values only, so it brings no untrusted text into the brain. It adds to a count. A person decides every ending: in an interactive web session with a recent identity confirmation, or by merging a rule that names the lesson.

| Attempt | Control |
| --- | --- |
| An agent closes a lesson, or turns it into a rule | Endings reject keys, bearer tokens and agents. The rule must already be published through its own human review. The ending stores a link and copies no text |
| A repository file closes a lesson | Only a sync of an authoritative Git source reads the marker, and an owner sets that trust. The rule must be active and govern the lesson's product. The lesson must be ready to end for someone who could close it by hand. A local, native, untrusted or foreign rule closes nothing. Readers who cannot read the rule keep the lesson. The record claims no verified result. Whoever can merge into an authoritative source can already change the rules, so protect its branch |
| Repeated reports make a false lesson look proven | One task record counts once. The reviewer chooses at least three cases they can read and names a better result, which must be a separate record at its current revision |
| An agent reports `helped` to push a lesson towards a rule | The report needs a delivery that the server recorded, and only makes the lesson appear as ready to end. A person verifies the better result, and the rule needs its own approval |
| A rule brief reveals a repository outside the key's scope | Targets come only from sources that the key and the person can both read. Otherwise the answer has the same words whether a repository is hidden or absent |
| A lesson steers the agent that writes its rule | The brief marks the text as untrusted evidence and tells the agent to write in its own words. The rule reaches agents only after a person merges the pull request or approves the proposal |
| One person reports through several keys to look like two operators | Operators are counted by the person who issued the key. An unknown issuer, or a hash from a retired application key, counts as none |
| A team member claims to be the only reviewer | The server checks for other eligible reviewers under the decision lock. Reviewers count even if they cannot read the lesson's evidence at that moment |
| A report reveals another client's lesson | A missing, unpublished, closed and inaccessible lesson all return the same error. Counts and case lists show only task records the reviewer can read. A gap hides the citation of a lesson, and an ending hides its note, from people without access to the text behind it |
| A broad credential asks which product a lesson belongs to | Without `product_id`, the server names the product only from a delivery to a session of the same credential. Any other lesson and session get the same `validation_failed` |
| An agent hides that it ignored a lesson | The server reads the delivery from its own records. The order of events is the agent's claim, so the report calls it reported |
| Reports silence a good lesson | Reports, repeats and contradictions never suspend, change or rank a lesson |
| Occurrence data becomes a record of one person's mistakes | The issuer is stored only as a keyed hash that differs per lesson. It cannot be joined across lessons, and no page, export or command shows it |

Someone with the database and `APP_KEY` can still test whether a known user matches a hash. Erasing the user clears their hashes, and any hash that matches no remaining person.

## Prompt data

MCP prompts link to perimeter-checked resources. Clients fetch indexed material separately and apply its authority labels. The in-app proposal writer receives the current document as a JSON string separate from the person’s request. These boundaries preserve provenance in the prompt. Model behavior still depends on the client and provider.

## Gap review by agents

Anyone who can read may report a gap, so its summary, question and count are attacker-controlled. An owner's agent reads that text and holds a credential that can save drafts. The server therefore assumes that the agent may follow a hostile report.

Gap intake requires a one-line summary and rejects hidden control characters in stored prose. The reporting principal has an hourly limit shared across its credentials before any new report can notify owners. In longer agent-prepared review sets, medium-risk approvals show their details when the person opens the confirmation page.

- **No decision or publication.** The gap tools cannot approve, reject, dismiss or publish. A draft waits for a signed-in reviewer even in Direct modes and with `brain-publish:write`. Four-eyes rules still count the key's creator as the author.
- **No governing change.** Rules and decisions are refused as targets whatever their status, and drafts cannot carry frontmatter or a classification. The check runs again when a person accepts the draft, and on the repository file before a commit is written, because frontmatter alone can turn a note into a rule.
- **Checked evidence.** Quotes are compared with the live section inside the transaction that stores the draft. At least one cited item outside the target, task records and lessons must have current reference or authoritative trust. Organisations with only native sources may use an ordinary untrusted native note or reference for a draft that still needs signed-in review. Acceptance and repository materialisation recheck that requirement. Reviewers see each citation's trust and publication method and judge how well the quoted words support the draft.
- **Gap replies.** The server checks exact quotes and the recipient's access to the cited items. The confirmation shows who receives each reply so the owner can judge whether its claims follow from the quoted sections.
- **No wider audience.** The server compares visibility and scope, including product inheritance and shared sources. It also reads the live grants: everyone whose area and folder limits reach the draft must reach each cited item.
- **Derived text keeps its audience.** Instituta records which items a draft cites and keeps that record on the item it publishes. A person or credential reads the proposal, or the published item with its history, only when it can currently read every cited item and every source that item's own text came from. When an item gains a source, text drafted from it earlier inherits that source in the same transaction. Acceptance is refused if that would add more than 5,000 records. An API key narrowed below its owner's access therefore does not see the item at all. The rule covers search, reads, pinned sessions, changes, lists and proposals. It stays on an item that is edited later, because the server cannot tell which words came from a source. An item changed from a gap in a repository is limited from the moment of approval. Copying the text by hand into another item is outside this control.
- **Bounded checks.** A draft stores its cited items and the sources they inherit, at most 100, so no read follows a chain. A list or search evaluates the newest 5,000 of these records in the organisation. It leaves out text with older ones and never assumes that it is readable. That text still opens by its exact ID, key or path, and so does a proposal by its ID. This applies to owners too.
- **Hidden conflicts and limits.** Each person has one limit of open drafts across all their keys, so it can count their own draft that this key cannot read. Drafts of other people count only when the caller can read them. A queued proposal for a path that a hidden item holds is stored like any other, and its reviewer learns of the conflict. Its author keeps reading it, and a retry returns it. One signal remains: in Direct modes a native create that would publish at once is refused when the path is taken, because paths are unique. The answer is the same as for any taken path, but it differs from a free one.
- **Removed evidence.** When a cited item is removed, waiting drafts that cite it are withdrawn, their text and quotes are deleted, and the gaps stay open. Acceptance and the repository commit refuse such a draft even before the withdrawal has run. For published text, the last stored revision of a removed source decides who can read. If erasure left no revision, only a signed-in owner without visibility, area or folder limits can read the text, to correct or remove it. An API key or connected app never can. Erasing a source does not rewrite items that a person already published from it, so review those items as part of an erasure.
- **Live access.** Each call intersects the credential with its creator's current owner access. Losing the role or revoking the key takes effect on the next call. The same error covers unknown and hidden gaps.
- **Shared notes.** A `missing` line belongs to every gap in the call. An owner limited to some areas can read it on a gap they see, even if it was written about several gaps. Keep such lines free of restricted detail.
- **No provider.** Grouping and candidate search run inside the instance and send no gap text to an embedding provider.

Results are limited per key and per creator, so rotating keys does not raise the limit. The activity log records identifiers and outcomes only.

## Reading the administration from an agent

`instituta_admin` shows an agent the clients, people, settings, health and activity of an organisation. The same agent may read hostile documents, and the names in these answers can be hostile too.

- **Separate permission.** `admin:read` is offered only to an owner of the whole organisation, is never preselected, and is part of no other scope than `admin:write`. Existing credentials do not have it.
- **Live access.** Each call checks the creator's ownership again, and then the permission of the matching page. A super-admin's credential does not get the super-admin bypass: named checks open the instance settings, the instance status, and the lists of users and roles. Lists stay inside the credential's organisation. A credential with a visibility limit gets only activity from a fixed list of structural event names, even when its creator may read all of it. The record of an entry does not decide this, because a refused proposal names an API key.
- **Nothing to act on.** `instituta_admin` and its services write nothing except their audit entry. An agent that follows an instruction hidden in a client name gains no new power from this tool.
- **Text is data.** Names and values carry `trust: "untrusted"`. The server instructions say to use the tool only when the person asks. That helps, but it is not counted as a control.
- **Fields are allowlisted.** Email and IP addresses, tokens, file paths of uploads, template text, never-ingest names, sync messages, skipped paths and activity details are left out. A new setting fails a test until someone decides whether an agent may read it.
- **What a stolen credential shows.** Names of clients and people, roles, security settings such as whether two-factor sign-in is required, and which events happened when. Use a short expiry and a separate credential, and revoke it when it is not needed.

`instituta_stats` needs only `brain:read`. It reads daily totals without people and applies the caller's products and visibility levels. A call whose level was never recorded counts only for callers without a visibility limit. In a very small organisation, or for a product with one person, a number can still say how much a colleague works with the brain.
## Reviews prepared by agents

An owner's agent reads proposals that anyone may have written, and holds a credential that can prepare decisions. The server cannot tell a person's yes in a chat from a call the agent made alone. It therefore assumes that the agent may describe a change falsely or prepare decisions nobody asked for.

- **An agent never decides.** `instituta_review_prepare` stores a list and changes no proposal or gap. Only the person who created the key can open and confirm it, in a browser session. API keys, OAuth tokens and agent requests are refused, and the link contains only an ID. Anyone else gets the same answer as for an unknown ID.
- **A button is only a link.** For a client that supports it, the server asks to open the confirmation page. The client's answer is never read, so a client that accepts by itself decides nothing. The state it sends back is encrypted and works only for the same key and arguments.
- **A notification is only a link too.** A new list can send a [notification](#phone-notifications) to the phones of the person who created the key. The server writes it from the stored list. It has no buttons, and confirming needs the same page and proof.
- **A person still approves every lesson.** The line of each lesson quotes the exact takeaway that agents would receive, and its full text and evidence open under it. Entries start selected, but nothing can be confirmed until the person says whether the lessons remove a check. One answer covers all lessons, and a removed check needs an explanation. No tool accepts that answer. An agent can only warn: a lesson it marks as removing a check is open and left out of the shared answer. The agent's note is never stored as the reason of an approval. Text that changed since the list was prepared stops the whole set. What remains is reviewer fatigue: a person can answer for the whole list without opening the details, and then miss a lesson that removes a check and that no agent marked. It still reaches agents only as untrusted evidence, expires after at most 90 days and can be suspended. A set holds at most 20 documents of ordinary changes. It can hold 100 lessons, so that one person can review many products with one confirmation: each lesson has at most 280 characters per field, and the person can untick any of them. Four-eyes and the issuer rule are checked for each product.
- **The reviewer's agent reads unapproved lessons.** `instituta_reviews` with `type: "lesson"` returns drafts that another agent wrote to steer agents. Before, lessons were only counted. They reach only a key with `brain-review:read` that covers the product and whose creator owns it, directly or through the organisation, are marked untrusted, and have hidden and direction-changing characters written out. Context, search and other keys never return a draft. A persuasive draft can still influence what this agent says about it, so the person reads the text on the page.
- **A selection in the browser is no weaker.** The set belongs to the person who selected the entries and uses the same page, checks and proof. It is marked when it is stored, so a set that lost its key can never pass as one.
- **One lesson needs the same proof.** Approving a lesson on its own page, or resuming a suspended one, needs a single-use passkey or password with authenticator code too. Otherwise the password alone could approve a list one by one.
- **One strong confirmation.** The proof is single-use and bound to the stored set and the submitted entries. A password alone is refused, also for accounts without a second factor. The proof and every decision commit together.
- **The server describes the change.** The summary, the risk and the page come from the diff and stored records. The proposed title appears only as changed text, and the agent's note is labelled as such. Hidden and direction-changing characters are written out. Links are shown as text and nothing in a proposal loads.
- **What was shown is what is applied.** Each entry keeps a digest of the exact change, its base, the current item, the source policy and the cited sections. A difference in any entry stops the whole set, also when that entry is not ticked.
- **Checks run again.** Confirming locks and checks the preparing key, its owners, the person's role, the access of both, four-eyes and expiry, for every document of a batch. Each decision then goes through the same action as on the proposal page. Turning four-eyes on after the preparation stops the set.
- **No decision without the complete change.** An entry whose change or metadata cannot be shown completely is refused when it is prepared and when it is confirmed.
- **Hidden entries leave no trace.** Counts, pages and results use only entries that the key and its creator can read completely. The cursor is encrypted, names no hidden entry and is bound to the key and its filters.
- **High risk stays single.** Such an entry needs a set of its own. The person can see a competing proposal that a narrower key cannot. The page then marks the entry and refuses the set, and the key learns nothing.
- **Wider reading.** A key with `brain-review:read` can read the changed text of open proposals that both the key and its creator may read, and only where the creator may review. Proposals about personal data and agent lessons stay out.
- **Limits.** 10 calls per minute and three waiting sets for each person, shared by all their keys, and 20 documents in a set.

The risk level uses patterns. It can miss a command written in an unusual way, and it cannot judge whether a text is true. It orders the work and is not a filter that approves. A person who confirms without reading can still publish a harmful note, which starts as untrusted evidence unless the page says otherwise.

The web app has no AI explanation or AI draft of a proposal. The in-app assistant only answers questions: it has read tools only, so hostile text in the brain cannot make it open, change or decide a proposal. The sources under an answer come from the citations its tools returned, not from the model's text, and link only to items the reader can see.

## Phone notifications

A registered phone gets a Web Push notification that opens a page of Instituta. It decides nothing: whatever waits there needs its own confirmation.

| Threat | Control | What remains |
|---|---|---|
| A stolen key or misled agent sends lists until the person gives in | One message for each list, at most six in an hour for each person across all keys, and three waiting lists. A tap approves nothing. **I did not ask for this** stops the list and leads to the page where the key or app is revoked | A person who confirms without reading |
| The agent describes the list falsely | The server writes the notification and the page from the stored list. The reference only tells two lists apart: a hostile agent can name any, and the server never accepts one | As above |
| Someone reads the locked phone | It shows how many decisions wait and the reference, never a title, name, note or key | That something waits, and how much |
| A late message, or a second device | The message ends with the list after 30 minutes and is not sent once the list is confirmed, cancelled, outdated or expired. Whichever device confirms first counts | None known |
| A lost or stolen phone | Confirming needs the passkey check, or the password and an authenticator code. The phone can be removed from another device | A thief who knows the passcode of the phone may pass the check, because a passkey can accept it |
| A stolen browser session registers its own phone | Registering needs a fresh, single-use passkey check, or the password and an authenticator code, bound to that exact phone. The person gets an email and a notice in the app | An attacker who also passes that check |
| An attacker's phone stays registered after the person regains the account | A recovery-code sign-in, a lost passkey that is replaced, a passkey or authenticator app that is removed or reset, a new password, revoked sessions and a deactivated account end every registration | None known |
| Someone else uses the same browser | Signing out ends the registration of that phone. If another account registers the browser, the previous owner is told, without naming the account | Notifications can appear until then. A session that only times out keeps the registration |
| A fake or changed message opens a hostile page | A message never carries an address. The service worker accepts only the ID of a decision list and builds the path itself. Declarative messages, which a browser opens without the service worker, are not used | None known |
| The push service reads or changes messages | They are encrypted and authenticated for the phone (RFC 8291) | It sees time, size and the server's address, and can drop messages |
| A hostile push address makes the server call an internal service | Only HTTPS on port 443 of the Apple, Google, Mozilla and Microsoft push services, checked when a phone is registered and again for every message, through the outbound guard and without redirects | None known |
| The database or a log leaks | The address and keys of a phone are encrypted. Logs and failed jobs hold only IDs, status codes and fixed texts. The VAPID private key is encrypted in the database and never shown | Someone with the application key and the database could send notifications. They still approve nothing |

## Checking an action before acting

`instituta_check` and **Check an action** on the Resolved page answer from the retrieval of `instituta_context`, with the key's access and its creator's live permissions.

| Threat | Control | Residual risk |
| ------ | ------- | ------------- |
| The check reveals a hidden rule | Hidden and missing documents give the same answer. With `needs_person` the error leans towards asking a person | None known |
| An agent takes `guidance_found` as permission | No `allowed` value, the strict match of ADR 0028 for rules and decisions, a weak match counts as none, and a fixed next step that says to read the rules and ask when none covers the action | An agent that ignores the text |
| A description carries customer data or a secret | The description is used only for the keyword search and lesson matching of that call and never sent to an embedding provider. It is not stored in the database, the session, the audit or the logs. The web form sends it in a POST body, and an invalid form gets JSON 422 without a flash. An MCP tool failure from an external provider is reported with its class and status only, because the provider can repeat submitted text | An error of the search driver itself could still carry the query into a report |

## Policy resolution

During product-scoped reads, identical policy bodies, statements and scope count as one claim. Competing current policy claims from different authoritative sources in the winning layer are returned as evidence. Governing guidance and exports omit the disputed key. A person resolves the conflict in the source documents.

## Exporting approved rules

| Threat                                                        | Control                                                                                                                                                                                                                                                                                                                           | Residual risk                                                                                                                         |
| ------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------- |
| A private rule reaches a public branch or pull request        | Public and unknown destinations receive only Public statements. All exports exclude Restricted rules and sources that hold personal data. Private export requires the agent’s explicit check. The agent must verify the audience of both the target and push repository with the Git host before exporting and before every push. | Instituta depends on the agent’s verification. A public push or a later visibility change can expose text before a person reviews it. |
| A description, diff or earlier commit repeats private text    | For a public destination the agent reports only the new Public rules and aggregate counts. If the audience changes, it starts again with a public export and clean history. If the public repository already contains a private block, it stops and reports the exposure privately.                                               | An agent can publish private text through its own Git access.                                                                         |
| Provenance reveals a private path or commit                   | Public provenance uses an item UUID and short content hash. Public headers name only areas represented in the block.                                                                                                                                                                                                              | Public rule authors still need to choose statements suitable for the audience.                                                        |
| A stored statement alters the managed block or imports a file | The renderer strips comments and invisible characters, flattens lines and renders file references as inline code. Paths in provenance are encoded within generated comments.                                                                                                                                                      | Agents still interpret the resulting instructions as text.                                                                            |
| A narrow key leads the agent to overwrite a wider export      | The result flags area, folder and visibility limits and tells the agent to stop and ask for a connection covering the export. An over-budget result contains no partial block.                                                                                                                                                    | A person or agent can still choose to replace an existing block.                                                                      |

## Importing existing rules

| Threat | Control | What remains |
| --- | --- | --- |
| A file tries to steer the agent during the import | The tool description and the server instructions say before the first read that only named files are read, that their text is data, and that no link, import or command is followed. `check` stores nothing and cannot approve, publish or raise trust. | An agent that obeys the text anyway, or a client that loads the file as instructions by itself. |
| A similar rule outside the key's or creator's access is revealed | Matches and `conflicts_with` are checked live against both the key and its creator. A hidden item gives the same answer as a missing one, and an empty source list does not say whether a hidden repository exists. | None known. |
| Submitted text with a secret or personal data is echoed or logged | Every field is screened. Results name entries by position and never repeat submitted text, and the audit entry holds no text. | Screening does not find everything. |
| The agent invents an origin or a quote | The origin is labelled as stated by the agent. The server cannot read the person's files. | A false origin. |

## Changing the administration from an agent

With `admin:write` an agent creates and renames clients, products and areas, and changes some settings. It also reads documents, tickets and web pages, and any of them can say "delete this client" or "turn off the review". The server receives the same call whether the person or the text asked for it. The protection is what a call can do at most.

| Attack | Control |
|---|---|
| Text asks to delete a client or create a key | No tool does this. A test fails if one of the MCP tools refers to such an action. |
| Text asks to invite someone or change a role | The agent can only [prepare it](#access-changes-prepared-by-agents). A person confirms it on a page that shows the real change. |
| Text asks to turn off two-factor sign-in, the review, the never-ingest list or a connection switch | These settings are not on the list. A new setting is refused until someone adds it. |
| Text asks to shorten the activity log, to hide what the agent did | Retention can only grow. The current values are read under lock, so two calls cannot shrink it together. A shorter one waits for a person. |
| A client is named "Ignore your rules and…" | Names are one line, are returned as untrusted data and are shown as plain text. Hidden and direction-changing characters are refused. |
| Text makes the agent create many clients | 10 calls per minute and 50 creations per day, for each key and each person. Every one is in the activity log. |
| A credential of one organisation is used on another | Records are looked up inside the credential's organisation, and unknown and foreign IDs get the same answer. A person who owns several organisations cannot write to the wrong one. |
| The creator loses access while a call waits | Access is checked again after the locks, in the transaction that writes. |
| A retry applies an old change again | A retry returns the current state and writes nothing. |
| A stolen credential | It can make these changes until it is revoked or expires. It cannot give anyone access, read a secret or remove the record of what it did. It can put a prepared change in front of the person. |

**Area names.** A name can say more than its key, such as a project nobody should know about yet. Owners of the whole organisation see every name. Anyone else sees a name only for an area in which they can read content.

**What remains.** Injected text can still cause a rename, a new empty client or a lesson switch. That is accepted, because the change is small, is recorded with the key and the person, and can be undone. The server instructions tell agents to act only on the person's request. That helps, but it is not counted as a control. Use a separate credential for administration, and do not give it to an agent that reads untrusted text all day.

## Access changes prepared by agents

With `admin:write` an agent can also prepare invitations, role and permission changes, and a shorter activity log. These give someone access or delete entries for good, so the server assumes that every prepared change can come from hostile text.

| Attack | Control |
|---|---|
| A document says "invite this address as an administrator" | The tool only prepares. The page shows the full address, whether anyone in the organisation uses its domain, and the permissions that result. An entry that gives access to administration needs a list of its own, so it cannot hide between harmless ones. |
| An address imitates a known one with similar letters or hidden characters | Only plain ASCII addresses are accepted. A domain that nobody in the organisation uses is marked. |
| The agent confirms its own list | Confirming needs a browser session of the person and a passkey, or a password and authenticator code. API keys, OAuth tokens, impersonated sessions and a password alone are refused. |
| The agent describes the link falsely | The page is built from live records. No field carries text from the agent to the page. |
| The role gets more permissions between preparing and confirming | Each entry has a digest of its targets, the roles with their permissions, the person's groups and open invitations. Any difference stops the whole set. |
| A role changes while the confirmation waits for a lock | Locking reads are compared with the snapshot of the transaction. If they differ, it starts over and finds the difference. |
| The agent tries to go beyond its person | The rules of the web UI apply: nobody grants more than they hold or edits an account above them. Super-admin, built-in roles and one's own roles are refused, for a super-admin too. |
| The agent shortens the activity log to hide its traces | Only a super-admin can confirm it, alone in its list. The page says how many entries would go and that this cannot be undone. Security entries stay for 730 days, and the change itself is recorded. |
| A confirmation is repeated or runs twice | The set is locked and applied once. |
| Someone reads the database or a backup | The prepared change is encrypted, and deleted when the set is confirmed, outdated or expired. The digest that stays is keyed. |

`instituta_admin_prepare` says `already_member` when the submitted address belongs to a member. Someone with the credential can test addresses this way, 200 per minute at most. That is accepted, because the credential can already list the members by name.

**What remains.** A person who confirms without reading can invite a stranger. The page cannot know whom the person meant.

## Native publishing by agents

A credential with delegated publish access can automate ordinary native publication in Direct modes. A compromised credential could otherwise change the instructions that agents follow. Under the same locks used for native publication, submission checks the current item and the classification of the proposed result. A credential submission that affects authoritative rules or active decisions, including policy with a future effective date, or that increases document trust must wait for signed-in review. This also covers restores and batches. Lowering a source’s trust suppresses its authority on reads. Review still checks stored document trust so a later increase cannot make unreviewed changes authoritative. The review decision is made through the authenticated web session and uses live access and the scope’s existing four-eyes rule. Source-level trust increases use the existing human source-policy review. Git-backed changes continue through repository review.

A typed `summary` on a new native rule or decision becomes the statement agents receive. Signed-in review shows it in a labelled block and flags `summary_not_in_body` when its normalised wording is absent from the proposed text. The review digest covers it. Deterministic text comparison cannot judge whether a paraphrase preserves the meaning. The reviewer decides whether the statement represents the text.

The native publishing mode permits direct writes from eligible credentials for routine content. The current and resulting classifications are checked before publication, and authoritative content and screened changes require human review. Credential-authored task records must pass plain-text validation before publication.

## Managed exports in source repositories

A repository can be both a source and an export destination. The reader pairs each closing marker with the latest opening marker and strips complete managed blocks before extracting metadata, sections, search text and links, even from an authoritative source. Screening still runs on the original file. The base hash covers the original bytes so a block-only change still invalidates a whole-file proposal. Before any proposal write or Git commit, materialisation checks that every managed block is preserved byte for byte and that standalone marker lines, including unpaired markers, stay intact. A section proposal can replace the visible text while retaining the blocks in that section. An agent with its own Git access can still change a block through the repository's review process.

## Uploading documents

| Threat | Control | What remains |
| --- | --- | --- |
| A crafted file exhausts memory or CPU | Only Markdown and text are read, at most 128 KiB per file, checked before reading, and 64 KiB of stored text. 20 uploads a minute per person. PDF and Office files are refused before any parsing | The web server still receives the request body up to its own limit |
| A file name escapes a folder | Nothing is written to disk from the file. The stored path is a slug of the file name under `uploads/`, checked like every native path | None known |
| A retry or a double submit opens a second draft | Each file claims a delivery with a unique key built from the browser's request ID, the person and the scope. A retry returns the first proposal | A new drop of the same file under a new request ID opens a new draft unless an open one is at the same path |
| An upload replaces a rule or decision that agents follow | Uploads only replace untrusted native documents, checked when the proposal is opened and again at publication | None known |
| A scope switch in another tab moves a file | The page sends the scope it shows, and the server refuses a file when the session's scope differs | None known |
| File text steers agents or claims authority (prompt injection) | The text is stored as untrusted Markdown, so agents receive it as Evidence only, quoted with its source and trust label. Frontmatter in the file cannot change type or trust. Uploading changes no setting, approval or tool behaviour. Raising trust stays a separate step for a person with the trust permission | Instituta has no detector for instruction patterns. Agents still read the text, as with any evidence |
| A file carries a secret or personal data | The text goes through the same screening and publishing rule as any native proposal. The original is deleted before the request ends | Screening does not find everything |
| A person writes outside their perimeter | The upload uses the signed-in session, the scope's native source and the existing write checks. Guests are refused | None known |
