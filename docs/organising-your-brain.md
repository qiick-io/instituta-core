# Organising your brain

> **Working name.** "Instituta" is a working name and may still change until legal clearance. Do not publish Packagist, GHCR, npm or a public domain until the maintainer says so.

How to place organisations, companies, products and sources so inheritance and perimeters stay clear. Grounded in [`SPEC.md`](SPEC.md) cases 1–8 and 10 (case 9 schema only) and the shipped tenancy model (`organisation` → `company` kind `own`|`client` → `product` with `inherits_from_parent`). For whether Instituta fits at all, start with [`use-cases.md`](use-cases.md).

## The hierarchy

```text
Organisation
├── Own company          (kind: own — created with the organisation)
│   └── Products…        (create these from the Clients area)
└── Client companies…    (kind: client)
    └── Products…        (create these from the Clients area)
```

| Level | What it is for |
| ----- | -------------- |
| **Organisation** | The tenancy boundary. Members, Git credentials and the Clients list belong to the organisation. Keys and grants are bound to a scope inside it (organisation, company or product). The never-ingest denylist is set for the whole instance. Organisation-level sources hold material every inheriting product may see. |
| **Company** | Either **your company** (`own`) or a **client** (`client`). Clients get their own pages, export and offboarding. |
| **Product** | A product line under your own company or a client company. Agents usually resolve “what applies here” at this level. |

First-run setup creates the organisation and its own company together. Add client companies from the **Clients** page. Use the own-company product list in the page header or **Manage products** on a client row to add products.

## Inheritance

When a product **inherits from parent** (`inherits_from_parent = true`, the default), resolved knowledge prefers:

**product → company → organisation**

Each resolved entry keeps its origin. A product's parent layers are its own company and the organisation.

Turn inheritance **off** to isolate the product's own perimeter from its parents. Group membership is always explicit.

## Explore the graph

Open **Graph** for an overview of the areas you can read. Each area node shows its item count. Click an area to see its items, or use the arrow keys to select it and press Enter. Search by title or stable key, narrow the graph with the Area filter, or select a product in the scope switcher. A link to an individual item opens its neighbourhood.

Choose **Load the whole brain** in the page header to show the rest of the items available in your current scope. The header shows progress as batches arrive. **Stop** keeps the batches already loaded, and **Continue loading** picks up where you stopped. Once loaded, the button shows the number of items and the time they were loaded; click it to refresh. Leaving the graph cancels loading. If you come back within ten minutes, the graph shows the loaded items at the same places and zoom.

Each background request reads up to 200 items and 1,000 distinct links, including links to items in earlier batches. The graph indicates when a batch's link cap leaves out connections. All requests use your current access and review permissions.

The browser endpoint allows 5 batch requests per second per session and 8 per second per user. If either limit is reached, the graph waits for the time in the `Retry-After` response header and retries the same batch. **Stop** also cancels this wait.

The area overview samples up to 200 readable items in rounds across areas and shows up to 1,000 distinct area connections. Linked items draw together after loading. On graphs with more than 600 items or 2,000 links, the canvas draws fewer background links and updates ambient motion less often. Zoom in for more detail, or select an item to show its visible connections. Drift and pulses pause while you zoom or drag. After about seven seconds of stillness, nodes drift more slowly and pulses become occasional. Interacting with the graph restores its usual motion. The graph follows your device’s reduced-motion preference.

## Rule and decision scope

A rule or decision without a product selector is a fleet default. It applies to every product that can read it within the existing perimeter. Put organisation-wide policy in an organisation source. A company source keeps its own access limits and sharing settings.

Put a product exception in that product's source, or set `product` to its slug or UUID in the frontmatter of an accessible parent note. Use the same `resolution_key` for the default and the exception. When both policies are visible and applicable, a context pack for the product includes only the active authoritative exception, even when the task uses the fleet default’s wording. Search and the resolved product view can show the fleet default marked as overridden, and the fleet default still applies elsewhere. A query without a product selection can see both, with their policy scopes labelled. When an agent describes a task with `instituta_context` and names one product, that product's exception applies as if it were selected. A one-word context lookup can find a rule by a term used in its body, such as a provider name, when the term appears in no matching rule title or heading. Use the paths in `omitted` to read governing rule candidates whose relevance was too low for the pack.

Brain health checks for repeated keys within each product scope. A registered product’s slug, UUID and source scope count as the same product. A fleet default and its product exception can share a key.

Visibility, source trust and credential grants still determine what can be read and used as a rule. Selecting an isolated product with an organisation or company credential can include fleet policy that the credential already covers. A product-only credential follows the configured inheritance boundary.

## Shared sources

**Share across clients and products** (`is_shared`) makes a company-level source readable in the other companies and their inheriting products within the same organisation. Visibility, folder, credential and personal-data limits still apply. Products with **Inherit from parent** off stay isolated. Writes, export and ownership require their own permissions. Changing sharing requires `can-manage-source-disclosure` and is recorded in Activity.

## Examples

### Freelancer with clients

- One organisation (you).
- Own company for your personal brand, rates deck, tooling prefs (sources at organisation or own-company scope).
- One **client** company per client; optional products under a client when they have more than one line of work.
- Put client deliverable repos under that client (and product). Keep your own notes under the own company or organisation scope.

### Company with its own products

- One organisation.
- Create your products under your own company.
- Put shared brand and engineering standards under your own company.
- Put product-specific rules and roadmaps under each product so overrides win with a clear origin.

### Agency with dozens of clients and products

- Organisation-level playbooks and standards so every inheriting client product can read them (case 4 inheritance).
- Own company for the agency’s internal brain (sources at organisation or own-company scope).
- One client company per customer; products under each client.
- Use client export and offboarding when a relationship ends (case 8).
- Turn inheritance off only on products that must ignore organisation or company defaults.

### Mixed: freelance clients plus your own product line

- Same organisation.
- Client companies for client work.
- Use your own company for your product line.
- Products that must not inherit organisation or company material: set **Inherit from parent** off (case 3).

## When to use a separate installation

Stay in **one** organisation whenever people and agents should share members, credentials and a single Clients list.

Use a **separate installation** (a second first-run setup on another deploy) when:

| Situation | Why |
| --------- | --- |
| **Hosted customers** | Each paying customer is planned as an isolated installation (SPEC case 9). Schema must not block that; do not put two customers’ brains in one organisation. |
| **Working inside someone else’s workspace** | You accept an invitation into *their* installation. Your own brain stays in yours. Sessions and keys never span organisations (case 5). |
| **Legally separate entities** | Different legal owners, retention or offboarding rules. Separate installations keep export and erasure boundaries honest. |

Do not stand up a second installation just to separate two products: use companies and products inside one organisation and turn inheritance off where separation is needed.

## Who can read it (visibility)

Grants, group Brain access and API keys carry a visibility ceiling of **Public**, **Internal** or **Restricted**. A reader only sees content at or below that ceiling. Role defaults apply when no explicit ceiling is set (guest → Public, member → Internal, owner → Restricted), but an explicit person or group ceiling can differ. An API key’s ceiling must also stay within a covering principal grant.

The source’s **Default visibility** controls who can see the source and sets the default and widest visibility for every item, including native notes. A synced item uses its file frontmatter or the optional repository `instituta.json` default if that declaration is narrower. A Restricted file in a Public source stays Restricted. A Public file in a Restricted source stays Restricted, and the sync report and Activity record that it was capped.

An authorised visibility change reclassifies current items immediately. Tightening a source also restricts earlier revisions, changes and aliases. Those historical records retain the tighter classification if the source is later widened.

| Level | Who can read it |
| ----- | --------------- |
| **Public** | Grants and keys whose ceiling includes Public. Guest seats default here (for example a client in the agency portal). |
| **Internal** | Grants and keys whose ceiling includes Internal. Member seats default here; guests need an explicit Internal-or-higher ceiling. |
| **Restricted** | Grants and keys whose ceiling includes Restricted. Owner seats default here; a key also needs a covering principal grant that reaches Restricted. |

Which one should you pick? Use **Public** for a public repository such as a UI kit; **Internal** for decisions and roadmaps; **Restricted** for contracts, personal data and security notes.

## Placing a source

A source is pinned to a scope: organisation, company or product (`scope_type` plus optional `company_id` / `product_id`).

Instituta creates a **Native store** automatically for each organisation, company and product. It appears in **Settings → Sources** for people with access to that scope. It starts as **Internal**, with sharing and personal-data ingestion off, and agents treat its content as **Evidence only**. Native stores require no connection or sync. They stay with their scope and are removed through scope erasure.

Use `instituta_propose` with `target: "native"` to submit a note to the selected scope's native store. Provide a lowercase relative Markdown path, such as `notes/meeting.md`. The store generates the stable key and uses **Inbox** when you omit the area. The tool returns the source ID and either the published revision ID or a web review link.

An agent with publish access can also create a rule or decision in the native store. It can give it a `summary`: the one-paragraph statement other agents receive. Without one, they receive the first paragraph. The review page shows the summary next to the text, and later edits keep it.

For a create without a destination, Instituta uses the scope's sole writable Git, GitHub or local source. It uses the native store when no such source is available. If several sources are eligible, pass `source_id`. Each proposal keeps its destination through review.

In **Add source → Review**, choose the organisation, company or product. The search fields show the destinations you can manage. With the relevant permission, create a client or product from Review.

| Put the source at… | When it holds… |
| ------------------ | -------------- |
| Organisation | Standards and material every inheriting product should see |
| Own company | Your company’s internal brain that is not client-specific |
| Client company | Material for that client as a whole |
| Product | Material for one product only |

In **Settings → Sources**, use **Move to another client or product** to reassign an existing source. You need permission to move sources, owner access to both locations in the same organisation, and you [confirm your identity](identity-confirmation.md). A cross-company move resets trust and requires fresh personal-data approval. See [How to organise sources](configuration.md#how-to-organise-sources).

After you add a source, keep the scheduler and queue worker running so sync stays current ([installation](installation.md#keeping-the-brain-fresh)).

## Uploading files

In **Settings → Sources**, choose **Add source → Upload files** and drop Markdown (`.md`) or text (`.txt`) files, up to 10 at a time, each with at most 64 KB of text. They go to the native store of the scope you are working in, so they follow its publishing rule: each file is saved at once or waits for review. Every file gets its own status, with a link to the saved document or to the proposal, or the reason it was not saved.

- Only the text is kept. The file itself is deleted right away.
- Headings become sections that agents can cite. The file name becomes the title.
- Agents use the text as **Evidence only**, also when the file claims to be a rule. Someone with trust permission can change that later.
- The text goes through the same secret and personal-data checks as other native changes. A longer document is refused, never cut: split it first.
- If you switch to another client or product in another tab, files from the open page are refused instead of landing in the new scope. Reload the page.
- Sending the same file again after a lost connection does not save it twice.
- Instituta does not read PDF or Word files yet. Ask your connected AI to read the file and save its text: see [Save a PDF or Word file](working-with-your-agent.md#save-a-pdf-or-word-file).

## Writing notes

Choose **Add source → New note** to write a note in Markdown in the native store of the scope you are working in. **Preview** shows it as the reading view will. If you switch to another client or product in another tab, the save is refused and your text stays in the editor. Headings become sections that agents can cite, and agents use the note as **Evidence only** until someone with trust permission changes it. Saving follows the scope's publishing rule, like an upload.

To change a native note or document, open it in the **Explorer**:

- **Propose change** opens the same editor with the current text. If someone else changed the note in the meantime, the save is refused with a message and your text stays in the editor: copy it, reopen the note and apply your change again.
- **Replace with a file** uploads a Markdown or text file as a new revision. The title stays, and the earlier revision stays in the history. It is offered only for **Evidence only** documents: uploaded text never replaces a document that agents treat as a rule or reference.

## Reviewing changes

Open **Review → Proposals** to accept or reject a proposal in your scope. With **All companies** selected, a product proposal still opens, and the organisation list includes ordinary proposals of the products you may review. You need a signed-in reviewer account. When you submit a Git proposal, Instituta checks its Markdown and metadata for detected secrets, personal data and the ingest denylist. It screens the final Markdown again before creating a review commit. If a check blocks publication, remove the sensitive material and submit the clean change for review. International phone numbers and numbers with contact labels are screened even if they resemble trademark registrations.

**Native publishing** shows the rule in force for the active scope. With **Edit publishing rule** an owner can set the active organisation, company or product to **Direct**, **Direct for publishers**, or **Always review**. A child scope uses the closest rule set above it until an owner sets its own. Without a rule at the root, a sole member gets Direct and a multi-member organisation gets Direct for publishers. An authorised operator can require review for the entire native source or for areas chosen from the known ones. To protect a new area before it has content, an organisation owner first creates it with **Manage areas** on the dashboard. Under Always review, the owner can require a second person to decide, including when a key submitted the draft.

Existing API keys and OAuth grants with `brain:write` can publish native changes immediately in a **Direct** scope. Choose **Always review** to require review for every native write. [Upgrade instructions](upgrade.md#native-publishing).

Native updates and deletions use the current revision ID from the citation. Deleting through a key requires the delegated delete scope and a qualified human reviewer. Every published change has a revision. To undo a change, submit `action: "restore"` with the source ID, stable key and path, the current `base_revision_id`, and the earlier `restore_revision_id`. After a deletion, use the tombstone revision as the base. A key's request to restore a deleted note always needs human review. A restored note keeps its identity and gets a new revision.

An eligible owner key can request native trust, visibility or company-level sharing through `instituta_source_update`. Review the request under **Review → Proposals**. Applying it requires a signed-in reviewer, the dedicated permission and [identity confirmation](identity-confirmation.md). Four-eyes rules also apply to these requests. A more restrictive visibility setting limits earlier revisions as well as future notes.

### Working through gaps with your agent

Owners can ask their own AI agent what is missing in the brain and let it prepare answers. The agent works over MCP and Instituta needs no AI provider for it.

1. In **Settings → API keys**, create a key and set **Review with your agent (MCP tools)** to Read or Write. Only an owner of the scope sees this permission. Add Brain Write if the agent should save drafts. When you connect an app instead, choose the same permission on the consent page.
2. Ask the agent what is missing. It lists similar reports as one topic with the number of reports.
3. Ask it to resolve a topic. It searches your sources and saves a draft that quotes them, or records in one line what no source says and who could answer.
4. Open the link it gives you. The proposal shows the change and every quoted source, and marks a source that changed since. Check that the quotes support the text, then accept or reject.

For bulk triage, ask the agent to prepare one list. It can archive gaps as obsolete, duplicates or noise, send a private reply to the reporter, or link a pull request in a connected GitHub source. Confirm the full selection once. A linked gap stays open until source sync sees the merge. An answer closes the report and leaves the brain unchanged.

The published item stays limited to people and keys that can read all the quoted sources. If a source is removed before you decide, Instituta withdraws the draft and leaves the gap open.

Accepting the proposal closes the gaps it answers. After a rejection they stay open. The agent cannot approve its own draft, and it cannot draft changes to rules or decisions. For those, use the gap to open a proposal yourself. If your scope requires a second reviewer, someone other than the creator of the key must decide.

### Asking your agent about your Instituta

Owners can ask their own AI agent how Instituta is set up and whether it runs well, without opening the web UI.

1. In **Settings → API keys**, create a key for the whole organisation and set **Administration (MCP tools)** to Read, or to Write if the agent should also [make small changes](#changing-your-instituta-with-your-agent). Only an owner of the whole organisation sees this permission. When you connect an app instead, tick the administration permission on the consent page. It is never selected for you.
2. Use a separate key or connection for this. An agent that reads web pages, tickets or email does not need it.
3. Ask, for example:
    - "Which clients and products do we have?"
    - "Who is in our organisation, and what can they do?"
    - "Is lesson recall on for the support product?"
    - "Is everything healthy, and what changed this week?"

The agent sees what you can see in the web UI at that moment. People and roles need the permission to show them, and instance settings need a super-admin. With Read it cannot change anything. Ask it for the page, and make the change there.

Secrets, email addresses and the details of an activity entry are never returned. Open the Activity page to see what exactly changed. A connected app, or a key limited to Internal or Public, lists only sign-ins and changes to clients, products, people, roles, keys and settings. For the rest, use a key with **Restricted** visibility. Every question is in the activity log too, with the key that asked.

Any agent that can read the brain can also answer "Is our brain used?" with the number of calls and tasks. The numbers never name a person.
### Reviewing proposals with your agent

You can review from your own AI agent and open Instituta only to confirm. A connected agent offers this at the start of a task. [Working with Instituta through your AI agent](working-with-your-agent.md) describes the whole flow. Use the same key as for gaps, with **Review with your agent (MCP tools)** set to Write.

1. Ask the agent what is waiting. It tells you how many proposals and gaps are open and groups the proposals by risk.
2. Go through them. For each proposal the agent reads you one sentence that Instituta wrote from the actual change, and can show the changed lines.
3. Say what you want, for example "approve the first three, reject the last one". The agent prepares the list and gives you a link. If you [registered a phone](configuration.md#phone-notifications) in your profile, it also shows a notification with the same reference.
4. Open the link or tap the notification while you are signed in. Check the list, untick what you do not want and confirm once with your passkey, or your password and an authenticator code. The link works for 30 minutes and only for you. If you did not ask for the list, choose **I did not ask for this**: nothing is applied, and the page leads you to the key or app that prepared it.
5. The agent reads the results and tells you what was applied. If the worker misses the earlier of the link expiry and 30 minutes after you confirmed, Instituta puts a notification in your inbox. Check which entries were applied and confirm a new list for the remaining decisions.

Instituta computes the risk from the change, not from what the proposer says:

- **High:** rules, decisions and authoritative content, changes to who can see or follow a document, deletions and restores, commands, images and other embedded content, hidden characters, a source or document that changed in the meantime, and changes that compete with another open proposal.
- **Medium:** other changes to an existing document, new documents without a checked source, and new links.
- **Low:** a short new note with checked sources and no links.

Risk helps you decide what to read first. It never approves anything, and a low risk does not mean that the text is true.

A high-risk proposal must be confirmed in a list of its own. Two changes to the same document cannot be approved in one list. A changed proposal or lesson can require a new set. A changed or unavailable gap fails individually and the other entries continue. One confirmation can cover all the gap decisions you prepared. A set can also include up to 100 proposal and lesson entries, with up to 20 documents from ordinary proposals. The confirmation page has a filter bar, a table with bulk selection, progress and an outcome for each entry. Everything starts selected. Each line shows what agents would receive from the lesson, and **Details** opens its full text, the links to its task records and the note of your agent. Untick what you do not want: it stays open for later. Say once for all lessons whether they remove a check or step, and explain it if so. You can answer differently for one lesson under **Details**. Your agent can mark a lesson that removes a check: that lesson is open and needs an answer of its own. An agent cannot answer for you. A lesson that your own key proposed must be approved by someone else if another reviewer is eligible. If your scope requires a second reviewer, you cannot approve what your own keys proposed.

Open **Review** and choose **All**, **Proposals**, **Lessons** or **Gaps** above the table. Each tab shows how many entries are open in your current scope, and **All** includes every entry you can see there. The tab is part of the URL, so you can share a filtered link or use Back to return to the previous view. Use **Filters** to narrow the list further, for example by status or proposal risk. To review several proposals or lessons together, select open entries, choose **Approve** or **Reject**, check the list on the next page and confirm it once.

### Changing your Instituta with your agent

With **Administration (MCP tools)** set to Write, you can ask for small changes. They apply at once, and the agent tells you the previous value so that you can undo them.

- "Add the client Harbor Coffee with a product called Online shop."
- "Rename the area Notes to Meeting notes."
- "Turn off lesson recall for the support product."
- "Turn off automatic lesson drafts after a failed check for all products of Harbor Coffee."
- "Keep the activity log for three years."

| The agent can | Only you can, in the web UI |
| --- | --- |
| Create and rename clients, products and areas | Delete, export or move them, change a slug or a logo |
| Change the lesson settings of a product, or the defaults for a client or the organisation, and apply them to all its products | Change who reviews and publishes |
| As a super-admin: change the default language, appearance and theme, and keep the activity log longer | Change every other instance setting |
| [Prepare](#inviting-people-and-changing-roles-with-your-agent) invitations, role changes and a shorter activity log | Confirm them |
| | Delete accounts, create roles, manage groups, create keys and enter secrets |

A rename changes the name that people see. The slug or area key stays, because notes, key limits and rules refer to it.

The agent works with your rights at that moment, and every change and refused attempt is in the activity log with the key. Use a separate key with a short expiry. A text that the agent reads could try to give it orders. That is why it can change only what you can undo, and everything else waits for you.

You can name areas without an agent too. Open the **Dashboard**, select the whole organisation and choose **Manage areas** under **Content by area**. A new area is offered at once when you limit a key or a group to areas.

### Inviting people and changing roles with your agent

With the same key you can ask your agent to prepare changes that need your confirmation:

- "Invite nina@example.com and tom@example.com as readers for the client Harbor Coffee."
- "Give Mara the role Editor and remove Reader."
- "Let the role Editor use the assistant."
- "Keep the activity log for only 400 days." This needs a super-admin.

1. The agent prepares the list and gives you a link. Nothing has changed yet and no email was sent.
2. Open the link while you are signed in. It works for 30 minutes and only for you.
3. Check what Instituta shows: the full email address, the roles and permissions before and after, and for the activity log how many entries would be deleted. A notice tells you when nobody in your organisation uses the domain of an address.
4. Untick what you do not want and confirm once with your passkey, or your password and an authenticator code. A password alone is not enough.
5. The agent reads the results and tells you what was applied.

A list has one kind of change. An invitation or role that can manage people, roles, sources or settings needs a list of its own, and so does every permission change and a shorter activity log. If anything changes before you confirm, for example what a role allows, nothing is applied and the agent has to prepare it again.

The agent can prepare only what you could do yourself in the web UI. It never prepares super-admin access or a change to your own roles. **Shortening the activity log cannot be undone.** It is the only such change that an agent can prepare.

If an invited person gets no email, open **Settings → Invitations** and send it again.

### Deactivating accounts

Deactivating an account in **Users** permanently revokes the API keys owned by that person and their agents. It also revokes the person's connected MCP apps. After reactivation, the person creates new keys and authorizes any apps they still need.

### Reviewing agent lessons

Open the lesson in **Review → Lessons**. With the organisation or a client selected in the header, the list includes the lessons of all products you own there. The page starts with the takeaway, which is the text agents would receive. Below it are the situation, the result, the facts and the records. Your answers are under **Your decision**, and the buttons are in the page header. Check the situation, what happened, the outcome, the scope and expiry, and the exact takeaway proposed for recall. For a success, capture what worked and under which conditions. For a mistake, capture what to try next time. Describe the process and leave out names and personal details. Open the linked records under **Pinned task records** to inspect the supporting evidence. Verify the takeaway against those records and the governing rules before choosing **Approve lesson**. Confirm with your passkey, or your password and an authenticator code. Record whether the takeaway removes a check or step and explain any removal in the decision note. Keep suspected causes out of the observed result unless the record confirms them. Reject unclear, incorrect or unsafe submissions and ask for a new draft when the text needs to change. Reload the review if Instituta reports that the preview changed. Expired drafts cannot be approved. If you issued the key that submitted the lesson, another eligible reviewer must approve it. You can approve it yourself only when you are the sole reviewer and the product does not require four-eyes.

Open an approved lesson's proposal to review the stored text. If you have deletion access, choose **Propose lesson removal** to open a deletion for review. Approval removes the lesson text, its pinned references and delivery records. Rejecting a lesson draft also deletes its text. For an immediate pause, use **Suspend lesson recall**. Restoring recall requires explicit review of the current revision. If a pinned record changed or is no longer available, submit a fresh draft with current evidence. An expired lesson or a lesson approved before evidence was required also needs a fresh draft.

#### Drafts from corrections and other signals

Agents can draft lessons from user corrections, reopened tasks, failed checks or review comments. Each event is on until an owner turns it off under [Settings → Agent lessons](#switches-and-pilot-keys).

A connected agent learns this from the first context answer of a task, so you do not have to tell it when to draft. These are ordinary drafts. Nobody receives them before a reviewer approves them.

The agent must cite a task record it can read, such as a short ticket summary stored in Instituta, and supply one to three readable evidence pins at fixed revisions. If the task has no record, the agent saves a short neutral one under `tasks` and cites it. In a **Direct** scope that record is published without review. The lesson itself always waits for you. Add the path prefix of those records to its key, for example `tasks` next to `agent-lessons`. A path prefix covers writing as well as reading, so set the product to **Always review** if the agent should not publish there. A new record then waits for you too, and the agent skips the lesson for that task.

Each key or connected app has a continuously refilled submission allowance shared across products. Organisation owners manage the allowance and open backlog on the Agent lessons settings page.

In **Review → Lessons** a badge shows how many similar drafts are open. Open one to see where it came from, how many separate tasks reported it, and the other drafts with their full text. Check whether they disagree. To see the text, you must be able to read the original task record and the pinned evidence. Otherwise the page shows a notice and another reviewer must decide. If the record was deleted, the lesson is no longer delivered and you can only reject the draft or propose its removal. The **Lessons** tab lists canonical drafts in priority order. You can narrow them by product, activity, signal or age and select up to 100 across pages. Each selected draft keeps its own decision and the list shares one confirmation. The task count and reported signals help you choose what to read first. After a single decision the page still links to the other drafts in the group.

#### Reviewer minutes

Instituta times each lesson from opening its page to the decision. A page left open for over an hour is recorded as not timed. Compare drafts from signals or groups with lessons submitted by hand and reviewed alone:

```bash
php artisan instituta:lesson-review-time <product-uuid>
```

The goal is a median at least 30% below the manual baseline. Read the sample sizes first. The report covers the product and never lists people.

#### When the same mistake returns

Tell your agents: "If a mistake covered by a published lesson happens again, report it with `instituta_feedback`, `kind: lesson_outcome` and the path of the task record." The [contract](CONTRACTS.md#313-instituta_feedback--post-gaps) lists the fields. Add: "If a lesson you received kept you from the mistake, report the outcome `helped`. If you followed it, report `applied`, and if it did not fit, `not_helped`. Without a task record, send only your context session." Without a record the session stands for the task: it counts once, only for a lesson that session received, and a later report with the record replaces it. An agent that submits a draft with exactly the text of an approved lesson adds a repeat to that lesson instead of a new draft. An agent that never received the lesson usually submits a new draft in its own words. Its review page then lists published lessons about a similar situation. Choose **Reject and count as a repeat** when it is the same mistake. The draft's tasks move to the published lesson.

```bash
php artisan instituta:lesson-effect <product-uuid>
```

The report divides repeated mistakes by all tasks of the same activity, over equally long periods before and after each approval, up to 90 days. A repeat enters the rate only when the report names a context session that started with the lesson's activity, once per session. Agents should therefore send `activity_type` when they start a task, or use a key bound to an activity. An agent with a key for the organisation or a client should also send `product_id`: a task that only names the product in its text is not counted, and neither is its repeat. The current day is included and still incomplete. The report shows a rate only from 20 tasks per period, with its 95% interval. The case that created the lesson is left out. It also shows:

- **Not delivered** repeats, which point to recall, and **delivered before** repeats, which point to wording or compliance.
- New mistakes that followed a lesson.
- How lessons ended, and the share with three or more cases that ended as a rule or a fix within 30 days.

For one lesson, open its proposal. **History** shows whether agents receive it now, when it was approved, how often it was delivered, how often agents reported that it helped, and how many repeats and new mistakes were reported. These are counts, not rates, and they name nobody.

Lessons submitted by hand or drafted before this version have no baseline, because nothing counted their cases before approval. For other lessons, cases before approval are counted only from the first draft on, so the earlier rate can be too low. The periods compare different tasks, and a change in reporting changes the rate. For stronger evidence, use the [paired replays](../evals/README.md#lesson-replays). No report has a breakdown by person.

#### Closing a lesson

A lesson is temporary. It should end as a rule, as a fix, or by expiring. Open the published lesson's proposal and choose under **Close this lesson**:

| Choice | Use it when | What you need |
| --- | --- | --- |
| **The cause is fixed** | A script, form or help article was corrected | A note on what was fixed, and the corrected entry if it is in Instituta |
| **A rule replaces it** | The advice should hold every time | The published rule in effect for this product, at least three separate cases and the task record of one better result |
| **It contradicts a rule** | The rule and the lesson disagree | The rule. This opens a contradiction under **Gaps** and leaves the lesson as it is |

**Lessons ready to end** at the top of **Review → Lessons** lists the lessons that have at least three separate cases and one task in which an agent reported that the lesson helped. Each line shows these counts and two buttons:

1. **Fix the cause** is the first choice. A CI check, a helper or a safer default needs no one to remember it. Fix it, then close the lesson with a note.
2. **Promote to a rule** is for advice that nothing can enforce. Prefer a few good rules.

Your agent sees the same list if its key has **Review with your agent (MCP tools)**. Ask it:

- "Which lessons are ready to end? Can we fix the cause?"
- "Write the rule for the first one and open a pull request."

Instituta gives the agent the lesson, its evidence and a suggested place for the rule. The agent writes the rule as a pull request in your Git source, and you review and merge it. If the agent sees no authoritative Git source, it asks you whether the rules live in a repository. If they do not, it proposes the rule in Instituta and you approve it.

The rule names the lesson in its front matter, as `lesson_ending: <lesson ID>`. Your merge is the approval: the next sync closes the lesson, links the rule and stops the delivery. **Activity** records it. This works only for an active rule from an authoritative Git source that governs the product. Agents whose key cannot read the rule keep the lesson until it expires. Close it by hand to end it for everyone before the sync does. Remove the line from the pull request if you want to close the lesson yourself.

You can always close a lesson by hand, for example with a rule without that line or one written in Instituta. The rule must be approved and published first, in the normal workflow. After a merge, wait for the next sync. Then close the lesson and name the rule. Instituta never turns lesson text into a rule. The rule must govern the lesson's product. A company or fleet rule from a Git source counts too, unless this product overrides it. A rule with a later effective date or further conditions does not count yet, and neither does any rule while the context is frozen. The form fills in the newest better result that an agent reported. Open it and each case before you confirm.

If another reviewer is eligible, the cases must come from at least two operators. An operator is the person who issued the reporting key, so several keys of one person count once. As the only eligible reviewer you can close the lesson with cases from one operator, and the record says so.

A closed lesson is no longer delivered from the next request. You cannot reopen it. If the problem returns, submit a new draft. Closing needs capture to be on. You can always suspend a lesson.

#### Switches and pilot keys

Open **Settings → Agent lessons** and choose the product under **Settings for**. The page opens on the scope selected in the header. In **Clients → products**, the **Agent lessons** button of a product opens the same settings in a drawer. You need to be an owner of the product without area or folder limits, and you see only the products you may change.

Capture, recall and each automatic signal start on. No lesson reaches another agent before a person approves it, also in a **Direct** scope.

- **Let agents propose lessons** opens the product for lesson submissions.
- **Show approved lessons to agents** delivers the exact approved text as quoted evidence below governing guidance.
- **Automatic drafts** has one switch per event.

**Submission limits.** The organisation selection shows the hourly rate and burst for each key or connected app and the open backlog per issuer and product. The defaults are 30 submissions per hour, a burst of 10 and five open drafts. Only an organisation owner can change them here.

**Defaults.** An owner of the whole organisation can also choose the organisation, a client or the own company under **Settings for**. A product follows its client, and a client follows the organisation, as long as **Use the defaults of …** is on. Turn it off to give a product its own settings or to opt it out. **Apply to all products of …** saves the page and removes the separate settings below it, after a confirmation. To switch lessons off everywhere, turn the switches off for the organisation and apply that to all products.

Changes apply to the next request and are recorded in the activity log with the old and new values. An empty value there means that the default applied. The console commands change one product and are recorded without a person:

```bash
php artisan instituta:lesson-recall <product-uuid> on
php artisan instituta:lesson-drafts <product-uuid> user_correction on --daily-limit=6
```

A key or connection for the organisation or a client can propose and receive lessons, and report outcomes, for every product it covers. The agent names the product with `product_id`. It also receives approved lessons when the task text names exactly one of the products.

Issue each participant a separate key with `brain:read` and `brain:write`, the `agent-lessons` path prefix and the narrowest prefixes and visibility needed for the supporting task records. Leave native publish, delete and source-management abilities off.

## Seeing what the brain is worth

Via MCP, `instituta_stats` with `view: items` lists the most opened, unread and most often deferred items in the period. It reports only readable items and contains no activity attributed to a person. See [the usage contract](CONTRACTS.md#3134-instituta_stats).

The Dashboard has two statistics tabs. Everyone with brain access can open them, and each number covers only what that person may read.

- **Value** shows how often agents call the brain and what context calls return. It also shows whether lessons work: repeat errors after approval per 100 tasks, the share of useful recalls and the share of lessons ready to end that ended within 30 days, each with the previous period, and a table of lessons by repeat errors. `instituta_stats` with `view: lessons` returns the same numbers. Below are lessons by activity, counting only lessons whose task record and pinned evidence you can read. Owners also see gaps, contradictions and review cost. Someone whose access is limited to areas or folders sees no call numbers, because one call can use several areas.
- **Activity** shows which areas are used on which days. Open an area for its items and an item for its sections. Choose one measure at a time: served, context, search, read or lessons delivered. Below are the most used items and sections, and active items that nobody used in 90 days.

On **Value**, **Estimated tokens sent to agents** shows daily P50 and P95 per MCP tool for the selected period and the seven days before it. Percentiles use the upper limits of grouped response sizes. Check the sample sizes, repeated and omitted shares, and the first observed dates of releases when comparing before and after a deployment. `instituta_stats` with `view: usage` returns the same estimates.

Days are UTC and totals are updated every hour. Days before recording started are shown as missing, not as zero.

The numbers describe the brain, not people. There is no statistic per person. Calls by agent type appear only when at least three people used that type in the last 30 days, and smaller types are combined. A rate appears only from 20 tasks, or 20 decisions for reviews. In a very small organisation a colleague may still guess whose work a number describes.

Low relevance and the time a reviewer spends are not measured yet.

## Related

- [Working with Instituta through your AI agent](working-with-your-agent.md)
- [Is Instituta right for me?](use-cases.md)
- [Specification](SPEC.md) (tenancy cases)
- [Configuration](configuration.md)
- [API / MCP usage](api-usage.md)
