# 0028 Rank rules on their own in context

## Status

Accepted

## Date

2026-12-23

## Context

Agents reported that `instituta_context` returned no rules for tasks a rule clearly governed. On a copy of the production content, 5 of 17 labelled tasks returned their rule. Two causes explain it.

- [ADR 0009](0009-rank-governing-context.md) compared each rule with the strongest hit of the whole brain. A specification of the same feature repeats the words of the task and scores several times higher than a rule of three sentences. The rule fell below half, or left the 30 candidates.
- A rule or decision with a `product` could govern only when the caller sent `product_id`. Agents name the product in the task instead, so the policy that applied was labelled `evidence`.

## Decision

Rank the eligible rules a second time on their own, by keyword, and keep those that score at least half the best rule and match two words of the task. Drop them when they score below 30% of the second-best item of the whole search. The runner-up is used because a single section can repeat the task almost word for word. Rules that qualified before still qualify. Return at most five, ordered by severity and relevance, and list the others in `omitted`.

Treat a visible product whose name or slug appears in the task as named. Its own policies can then govern. If the task names one product, its exceptions override the fleet defaults on the same `resolution_key` in the same company or in the organisation. Organisation and company credentials follow the same rule, so `rules` and the sections marked `governing` agree. The item query stays unscoped, so access does not change and `product_id` stays null.

After the leading governing section and the strongest evidence, only governing sections that score at least half the best hit stay ahead of evidence.

## Alternatives considered

- Taking the rules from the 200 sections MySQL already ranks. Broad matches fill that shortlist first, so 6 of 11 held-out tasks lost their rule.
- Running the whole search twice. It read the section bodies twice and could exceed the MCP database budget.
- Selecting the named product. A product selection also limits the read to the company layers of that product and can empty the answer when the policies live in another company.
- Lowering the threshold against the whole brain. It admits unrelated rules before it reaches the buried ones.
- Returning decisions in `rules`. A decision has no single statement to follow, and its governing section already leads `sections`.

## Consequences

On MySQL the rules get a shortlist of their own from one bounded query and share one read of the section bodies with the whole search. Above 1,024 rules they use the general shortlist. Other databases rank the rules in a second query. A product with a common word as its name is treated as named whenever the word appears, and its rules must still match the task. With embeddings on, scores are normalized, so the 30% floor has little effect and the other two conditions decide. A rule that shares no words with the task is still missed. The v6 eval keeps the reported tasks from regressing.
