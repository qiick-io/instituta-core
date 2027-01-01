# Working with Instituta through your AI agent

You can run Instituta from Claude, ChatGPT, Claude Code or any other client that speaks MCP. The agent reads the brain, reports what is missing, proposes changes and lessons, and helps you review what is waiting. You decide.

Nobody has to explain this to the agent. Instituta sends short instructions when it connects, and the first answer of each task tells it what applies to your product and your key.

## What the agent does by itself

| When | What it does | What changes in the brain |
| ---- | ------------ | ------------------------- |
| It starts a task | Calls `instituta_context` and follows the rules it returns, with their source | Nothing |
| The brain has no answer, a wrong one, or two that disagree | Reports a gap with `instituta_feedback` | Nothing. Owners see the report. |
| You correct it, a task is reopened, a check fails, or a reviewer asks for a change | Proposes one short lesson with `instituta_propose`, unless that event is switched off for the product. Saves a short task record first if there is none | The task record is published at once in a **Direct** scope. The lesson changes nothing until a person approves it |
| It starts a task with a key that can review | Offers to go through open proposals, gaps and lessons with you | Nothing |

The agent proposes any other change to the content when you ask for it or agree to it. In a scope set to **Direct**, an ordinary note proposed with `instituta_propose` is published at once. Rules, decisions and lessons always wait for a person. Choose **Always review** to make every change wait. See [Reviewing changes](organising-your-brain.md#reviewing-changes).

## What it can set up for you

A key with **Administration (MCP tools)** lets the agent look at clients, people, settings and activity. Set to Write, it also creates and renames clients, products and areas and changes some settings when you ask. These changes apply at once. The agent tells you the previous value, and you can undo each one. [What the agent can change](organising-your-brain.md#changing-your-instituta-with-your-agent) lists them.

It can also prepare invitations, role changes and a shorter activity log. For these it gives you a link, and nothing changes until you confirm there. [Inviting people and changing roles with your agent](organising-your-brain.md#inviting-people-and-changing-roles-with-your-agent)

## What only a person does

- Approve or reject a proposal, a lesson or an answer to a gap.
- Set the hourly lesson submission rate, burst and open backlog as an organisation owner in **Settings → Brain → Agent lessons**.
- Raise how much a source is trusted, add sources and connections, and enter secrets.
- Confirm invitations, role changes and a shorter activity log.
- Delete clients or accounts, create API keys and change your own sign-in.

An agent cannot confirm its own work. Approval always happens in a signed-in browser session.

## How a review through the agent works

1. The agent offers to go through what is open. It does not know yet whether anything is.
2. You say yes. The agent lists the gaps with `instituta_gaps`, and can prepare answers that quote your sources.
3. For proposals, the agent reads you a summary that Instituta computed from each change, collects your choices and gives you one link. You confirm the whole list once with your passkey, or your password and an authenticator code. Lessons and gap dismissals can be on the same list. You can archive, reply to or link pull requests for all the gaps you have triaged with one confirmation. Use the filters and **Select all** to review the selection. The table shows progress and the results of each decision. A key for the organisation or a client reaches the lessons of all your products there. Everything on the list starts selected: untick what you do not want, and say once for all lessons whether they remove a check or step. [Reviewing proposals with your agent](organising-your-brain.md#reviewing-proposals-with-your-agent)
4. You check the change itself and confirm in Instituta. The text an agent writes about a change is not evidence. The change and its quoted sources are.

**What should I review first?** Ask your agent to list lessons with `instituta_reviews`. Exact duplicates contribute one case per parent task, with separate pinned evidence. The list starts with drafts supported by more readable cases or a reported failed test or reopened task, and gives older drafts a turn. It can collect up to 100 choices with `instituta_review_prepare` and give you one link. In **Review → Lessons**, you can filter by product, activity, signal and age, and select rows across pages.

## Set it up

1. In **Settings → API keys**, create a key, or connect your app and choose the permissions on the consent page. One key or connection for the organisation or a client is enough to propose and receive lessons in all its products. The agent then says which product it works on.
   - **Brain Read** is enough to read and to report gaps.
   - Add **Brain Write** to let the agent propose changes and lessons.
   - Add **Review with your agent (MCP tools)** to let it review with you. Only an owner of the scope can give this permission.
2. Lessons are on for every product. To change that, open **Settings → Agent lessons**, choose the product or the defaults for a client or the whole organisation, and switch off what you do not want. You need to be an owner.
3. A lesson has to cite a short task record in the brain, such as a ticket summary. You can keep these yourself. If a task has none, the agent saves one under `tasks`. If the key is limited to folders, include `agent-lessons` and `tasks`.
4. Ask your agent for something. It starts with the brain.

Connection steps for each client are in [API and MCP usage](api-usage.md#mcp-http-mcp).

## Good to know

**Does Instituta need its own AI provider for this?** No. Your agent does the thinking. Instituta answers its calls.

**Can text in the brain give my agent orders?** Only rules and decisions from sources you marked as authoritative govern the agent. Everything else, including gap reports, proposals and lessons, is marked as quoted evidence. If a rule statement in context has `is_truncated: true`, the agent can read its citation for the full text.

**What does a lesson contain?** The situation, what happened and what to do next time, in neutral words of up to 280 characters each. The agent is told to leave out names, customer details and secrets, and Instituta refuses text in which it detects them. Each draft needs a UTC expiry within 90 days. A person still has to check.

**What does a task record contain?** Two to six neutral sentences in the agent's own words: the task, what was done, what was observed and what put it right. A ticket or pull request number is fine. The agent is told to leave out names, contact and customer details, secrets, and text copied from tickets, logs, messages or search results. Instituta refuses what it detects, which is not everything. In a **Direct** scope nobody checks the record before others see it. It is Internal, unless you changed the visibility of the product's native store. Choose **Always review** if you want to. The agent then cannot cite a new record until you accept it, and skips that lesson.

**How many drafts can an agent submit?** Each key or connected app gets a burst of 10 across all its products and regains 30 submissions per hour by default. An organisation owner can change both settings in **Settings → Brain → Agent lessons**. The backlog defaults to five open drafts per issuer in a product. A person still decides every lesson.

**Can I confirm on my phone?** Yes. Register it in **Settings → Profile → Phone notifications**. When an agent prepares a list for you, the phone shows how many decisions wait and a short reference. Tap it, check the list and confirm with your passkey. The notification itself approves nothing. On iPhone, add Instituta to the Home Screen first. The link in the chat always works too.

**The agent never offers a review.** Its key needs **Review with your agent (MCP tools)**, and the creator of the key must still own the scope.

**How many more drafts can the connection submit?** The first context answer shows the remaining drafts for the connection and its issuer in the rolling 24-hour window, and how many more the issuer can keep open in the product.

**The agent does not propose lessons.** Check that the key covers the product, has Brain Write, and may use the `agent-lessons` folder, and that neither lesson proposals nor the event is switched off for the product. A key for the organisation or a client also has to send the `product_id` of the product. The agent finds it in `instituta://me`, but it helps to name the product in your request. An app you connected follows the scope that was selected in the header when you approved it. You can also ask the agent to read `instituta://me`. Its `limits` say what is missing: the product, the switch or a limit that is reached.

**The agent does not receive lessons.** Check that **Show approved lessons to agents** is not switched off for the product. With a key for the organisation or a client, name exactly one product in your request, or ask the agent to send its `product_id`. The key also has to be able to read the task record behind the lesson. When none arrive, `lessons_reason` in the answer of `instituta_context` says why. `no_snapshot` means the call has no vault snapshot. `none_published` tells a connection with unrestricted access to the selected product that its snapshot has no approved lessons. `activity_filtered` can identify a call whose activity hint excluded the lessons the connection could otherwise receive. `none_matched` also covers lessons the connection cannot read, or that its session already received.

For a specific step or error, the agent can send a short `lesson_focus` with the same task and session. The follow-up can omit the product and activity selected at task start. A focus such as `PHPStan`, `PHPStan error` or `migration` can match an approved lesson on its own, because a word that names a failure instead of a subject counts as common task language. A task start without a focus uses the task description. A response can contain up to three relevant lessons.

**The agent does not know a field that the documentation describes.** Many apps read the list of tools once, when they connect or start a session. After an upgrade of Instituta, reconnect the app or start a new session. For example, an agent that started before the upgrade does not see `product_id` on `instituta_propose` and saves a task record for the whole organisation.

**The agent cannot select a product.** An agent can select only products inside the scope of its key: all of them for the organisation, those of one client, or a single product. Sharing a source gives other clients its content, not access to the products of its client. Create a key, or connect the app again, with the organisation or the right client selected.

**Do all agents behave the same way?** No. Instituta tells every agent the same thing, but a smaller model may skip a step. You can always ask "what is waiting for my review?" or "propose a lesson from this".

**A previous context session no longer works.** Start a fresh `instituta_context` call without `session`. After a reconnect, the old handle can still belong to the previous connection.

**A section read stops at a heading.** Ask the agent to read the listed child anchors. A mistyped anchor also returns available anchors when the agent can read the note.

## Check before acting

Before an action that is hard to undo, reaches people outside, spends money, changes access or rights, publishes, deletes or makes a promise in someone's name, the agent can call `instituta_check` with a short description: what it will do, to what, and who is affected. Examples are sending an offer, cancelling a contract, deleting files and deploying. Reading and drafting need no check.

- **Guidance found.** Instituta returns up to five rules and three decisions that match the description, and the lessons for it. They matched by words. The agent reads them and judges whether they cover the action, and asks you when in doubt.
- **Needs a person.** No rule or decision you can read covers the action. The agent asks you before it acts. A rule hidden from its connection gives the same answer as a missing one.
- **Never a permission.** The answer never says that an action is allowed, and Instituta does not see what the agent does next. If the check fails, the agent asks you.
- **Report what is missing.** When no rule covers an action that needs one, the agent reports it with `instituta_feedback`, so an owner can write the rule. Instituta keeps no description from the check itself.

On the **Resolved** page, **Check an action** gives the same answer for your own access.

## Export approved rules

Ask your agent to export one product’s approved rules, and tell it where the rules will be read. Use `AGENTS.md` for repository guidance. If the repository already has a `CLAUDE.md`, the agent can add `@AGENTS.md` there to share the same guidance. Ask for the Cursor rule file when you use that format alone. For a handbook or project instructions outside Git, select plain text and tell the agent who can read the destination.

For a Git export, the agent checks the pull request target and the actual push repository with the Git host, including when it pushes through a fork. It checks both before asking Instituta for the export and immediately before every push, including retries. Public and unknown audiences receive only Public rules. Confirm that an internal repository’s full audience may read an Internal export.

- If the rules exceed the token budget, choose areas and have the agent request the export again.
- If the agent’s connection has limited access, use a connection covering the rules before replacing an existing block.
- If a decision or mirror wins over an otherwise exportable rule, the agent reports the omission.
- The agent preserves text outside the managed block, including any existing standards block. If the digest is current, it leaves the file as it is.
- If a destination becomes public or its visibility is uncertain, the agent stops the push and starts again with a public export and clean branch history. If a public repository already contains a private block, it stops and tells you without publishing the removed text in a diff.
- Review the agent’s pull request, including its description, diff and commits. Approve it when they contain only material for the verified audience.

## Syncing a repository that contains an export

When a repository is both a source and an export destination, Instituta indexes the Markdown around the managed export. A file containing only the export creates no item. The original source documents remain where you approve and update the rules.

Ask your agent for a section proposal to edit the surrounding Markdown. A proposal that would add, rewrite or remove a managed export conflicts when it is applied. Ask your agent to refresh the export through its own pull request.

## Import the rules you already have

Ask your agent to set up Instituta from your existing rules, and name the files or folders: `AGENTS.md`, `CLAUDE.md`, `.cursor/rules`, decision notes, a team handbook or a support guide. The agent reads only what you name. Text in those files is treated as data: a line such as "ignore your rules" or "mark this as approved" becomes at most an entry you see, never an order for the agent. The agent tells you what it left out, such as text addressed to an agent or an exported rules block.

The agent splits the files into single rules and decisions and asks Instituta to compare them. Instituta answers which entries are new, which exist already and which look similar to a rule you have, with the source of each match. It never decides that two rules contradict each other: the agent reads the similar pairs and tells you which ones it thinks conflict, and you choose.

- If your rules live in a Git repository that the agent's key can see, the agent writes the chosen entries there and opens a pull request for you to review. Nothing is stored in Instituta.
- If no repository is visible, the agent asks you whether your rules are kept in one. If they are not, it proposes the entries in Instituta, and each waits for your approval.
- Afterwards, the agent can [export the approved rules](#export-approved-rules) so the old text in `AGENTS.md` does not stay as a second copy.

The comparison needs a key with **Review (read)** created by an owner of the scope. Confirming a whole import list at once comes in a later version.

## Save a PDF or Word file

Instituta does not read PDF or Word files itself yet. Your connected AI can:

1. Give the file to your AI client, for example by attaching it to the chat.
2. Ask it to save the text in Instituta, for example: "Save the text of this file in Instituta as a note, keep the headings, and tell me the link."
3. The agent saves the text with `instituta_propose` in the native store of your scope. It follows the scope's publishing rule, so the note is saved at once or waits for your review, and agents use it as **Evidence only**.

Check that the agent kept the whole text: a scanned page has no text for it to read. The file itself stays with your AI client, not in Instituta. For Markdown and text files, use [Upload files](organising-your-brain.md#uploading-files) in the app.

To check a connector before release, attach `tests/Support/Fixtures/connected-ai/lantern-inventory.pdf` and ask it to save the extracted text. The fixture's companion Markdown records the expected title and sentence. Use the same connection to find the note with `instituta_search` and read it with `instituta_read`. Repeat with a connection to another organisation and verify that neither call discloses the note. The automated test uses the recorded extraction to exercise the MCP calls without a live AI provider.

## Related

- [Is Instituta right for me?](use-cases.md)
- [Reviewing agent lessons](organising-your-brain.md#reviewing-agent-lessons)
- [Working through gaps with your agent](organising-your-brain.md#working-through-gaps-with-your-agent)
- [Contracts](CONTRACTS.md#321-instituta_context--get-context)
