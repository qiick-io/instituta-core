# Working with Instituta through your AI agent

You can run Instituta from Claude, ChatGPT, Claude Code or any other client that speaks MCP. The agent reads the brain, reports what is missing, proposes changes and lessons, and helps you review what is waiting. You decide.

Nobody has to explain this to the agent. Instituta sends short instructions when it connects, and the first answer of each task tells it what applies to your product and your key.

## What the agent does by itself

| When | What it does | What changes in the brain |
| ---- | ------------ | ------------------------- |
| It starts a task | Calls `instituta_context` and follows the rules it returns, with their source | Nothing |
| The brain has no answer, a wrong one, or two that disagree | Reports a gap with `instituta_feedback` | Nothing. Owners see the report. |
| You correct it, a task is reopened, a check fails, or a reviewer asks for a change | Proposes one short lesson with `instituta_propose`, if that event is switched on for the product | Nothing until a person approves the lesson |
| Something waits for your review | Tells you how many proposals, gaps and lessons are open, and offers to go through them | Nothing |

The agent proposes any other change when you ask for it or agree to it. In a scope set to **Direct**, an ordinary note proposed with `instituta_propose` is published at once. Rules, decisions and lessons always wait for a person. Choose **Always review** to make every change wait. See [Reviewing changes](organising-your-brain.md#reviewing-changes).

## What only a person does

- Approve or reject a proposal, a lesson or an answer to a gap.
- Switch lessons on, choose which events create drafts, and set the daily limit.
- Raise how much a source is trusted, add sources and connections, and enter secrets.

An agent cannot confirm its own work. Approval always happens in a signed-in browser session.

## How a review through the agent works

1. The agent says what is waiting, for example "2 proposals and 1 gap". It sees counts only, up to "20+", for records that both the key and the person who created it can read.
2. You say yes. The agent opens the gaps with `instituta_gaps`, and can prepare answers that quote your sources.
3. For proposals and lessons, the agent uses `instituta_reviews` and `instituta_review_prepare` when your version of Instituta offers them ([#784](https://github.com/qiick-io/instituta-core/issues/784)). Otherwise it gives you the link to **Review → Proposals**.
4. You check the change itself and confirm in Instituta. The text an agent writes about a change is not evidence. The change and its quoted sources are.

## Set it up

1. In **Settings → API keys**, create a key for the product, or connect your app and choose the permissions on the consent page.
   - **Brain Read** is enough to read and to report gaps.
   - Add **Brain Write** to let the agent propose changes and lessons.
   - Add **Gap review (MCP tools)** to let it tell you what is waiting. Only an owner of the scope can give this permission.
2. Select the product in the header and open **Settings → Agent lessons**. Turn on **Let agents propose lessons** and the events that should create a draft. You need to be an owner of the product.
3. Keep short task records in the brain, such as ticket summaries. A lesson has to cite one that the agent can read. If the key is limited to folders, include `agent-lessons` and the folder of those records.
4. Ask your agent for something. It starts with the brain.

Connection steps for each client are in [API and MCP usage](api-usage.md#mcp-http-mcp).

## Good to know

**Does Instituta need its own AI provider for this?** No. Your agent does the thinking. Instituta answers its calls.

**Can text in the brain give my agent orders?** Only rules and decisions from sources you marked as authoritative govern the agent. Everything else, including gap reports, proposals and lessons, is marked as quoted evidence.

**What does a lesson contain?** The situation, what happened and what to do next time, in neutral words of up to 280 characters each. The agent is told to leave out names, customer details and secrets, and Instituta refuses text in which it detects them. A person still has to check.

**How many drafts can an agent create?** 3 automatic drafts a day for each person who issued keys, unless you change it, with at most 5 open at a time. The whole organisation is limited to 20 a day.

**The agent never mentions pending reviews.** Its key needs **Gap review (MCP tools)**, the creator of the key must still own the scope, and something must be open. The counts are also left out when the database is too slow to answer in time, or when most of the open records are hidden from the key or its creator.

**The agent does not propose lessons.** Check that the key belongs to the product itself, has Brain Write, and may use the `agent-lessons` folder, and that the event is switched on.

**Do all agents behave the same way?** No. Instituta tells every agent the same thing, but a smaller model may skip a step. You can always ask "what is waiting for my review?" or "propose a lesson from this".

## Related

- [Is Instituta right for me?](use-cases.md)
- [Reviewing agent lessons](organising-your-brain.md#reviewing-agent-lessons)
- [Working through gaps with your agent](organising-your-brain.md#working-through-gaps-with-your-agent)
- [Contracts](CONTRACTS.md#321-instituta_context--get-context)
