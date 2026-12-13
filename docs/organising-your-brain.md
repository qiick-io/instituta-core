# Organising your brain

> **Working name.** "Instituta" is a working name pending legal clearance. This repository stays private; do not publish Packagist, GHCR, npm or a public domain until the maintainer says so.

How to place organisations, companies, products and sources so inheritance and perimeters stay clear. Grounded in [`SPEC.md`](SPEC.md) cases 1–8 and the shipped tenancy model (`organisation` → `company` kind `own`|`client` → `product` with `inherits_from_parent`). For whether Instituta fits at all, start with [`use-cases.md`](use-cases.md).

## The hierarchy

```text
Organisation
├── Own company          (kind: own — created with the organisation)
│   └── Products…
└── Client companies…    (kind: client)
    └── Products…
```

| Level | What it is for |
| ----- | -------------- |
| **Organisation** | The tenancy boundary. Grants, API keys, Git credentials and the never-ingest denylist live here. Org-level sources hold material every inheriting product may see. |
| **Company** | Either **your company** (`own`) or a **client** (`client`). Clients get their own pages, export and offboarding. |
| **Product** | A product line under a company. Agents usually resolve “what applies here” at this level. |

First-run setup creates the organisation and its own company together. Add client companies and products from the Clients area when you need them.

## Inheritance

When a product **inherits from parent** (`inherits_from_parent = true`, the default), resolved knowledge prefers:

**product → company → organisation**

Each resolved entry keeps its origin. A product-level rule with the same key wins over a company or organisation rule.

Turn inheritance **off** on a product that must not see parent brand or rules (unrelated products under one company, or a client product that must stay sealed). Grouping of products is always explicit; switching inheritance off never invents group membership.

## Shared sources

Mark a source **shared** when it is platform material no single product owns (coding standards, a design registry, a shared playbook). Products then **reference** that source by id and version; they do not copy its files.

Today you can set the shared flag when adding or editing a source. **Coming soon (Team Leader item 259):** perimeter reads for shared sources are corrected so every product that should see a shared source actually does (`is_shared` fix). Until that lands, treat shared sources as the intended model and verify resolved views after you mark one.

## Examples

### Freelancer with clients

- One organisation (you).
- Own company for your personal brand, rates deck, tooling prefs.
- One **client** company per client; optional products under a client when they have more than one line of work.
- Put client deliverable repos under that client (and product). Keep your own notes under the own company.

### Company with its own products

- One organisation; own company; one product per shipped product (case 1 or 2).
- Put shared brand and engineering standards at organisation (or own-company) level.
- Put product-specific rules and roadmaps under each product so overrides win with a clear origin.

### Agency with dozens of clients and products

- Organisation-level playbooks and standards so every inheriting client product can read them (case 4 + 6).
- Own company for the agency’s internal brain.
- One client company per customer; products under each client.
- Use client export and offboarding when a relationship ends (case 8).
- Turn inheritance off only on products that must ignore agency defaults.

### Mixed: freelance clients plus your own product line

- Same organisation.
- Own company → products for your product line.
- Client companies for client work.
- Products that must not inherit client or agency material: set **Inherit from parent** off (case 3).

## When to use more than one organisation

Stay in **one** organisation whenever people and agents should share grants, credentials and a single Clients list.

Use a **second organisation** (or a second install) when:

| Situation | Why |
| --------- | --- |
| **Hosted customers** | Each paying customer is planned as an isolated installation (SPEC case 9). Schema must not block that; do not put two customers’ brains in one organisation. |
| **Working inside someone else’s workspace** | You are a guest in their organisation. Your own brain stays in yours. Sessions and keys never span organisations (case 5). |
| **Legally separate entities** | Different legal owners, retention or offboarding rules. Separate organisations keep export and erasure boundaries honest. |

Do not create a second organisation just to separate two products: use products (and inheritance off when needed) inside one organisation.

## Placing a source

A source is pinned to a scope: organisation, company or product (`scope_type` plus optional `company_id` / `product_id`).

**Today:** switch to the destination scope in the header scope switcher, then **Add source**. The new source lands in that session perimeter. Prefer:

| Put the source at… | When it holds… |
| ------------------ | -------------- |
| Organisation | Standards and shared material every inheriting product should see |
| Own company | Your company’s internal brain that is not client-specific |
| Client company | Material for that client as a whole |
| Product | Material for one product only |

**Coming soon (Team Leader item 259):**

- A **scope selector on the Add source Review step**, so you can choose organisation / company / product (and create a client or product inline when you have permission) without relying only on the header switcher.
- **Move source** between clients or products in the same organisation (permission-gated, password step-up). Until then, place the source correctly at add time; there is no supported UI move on `develop`.

After you add a source, keep the scheduler and queue worker running so sync stays current ([installation](installation.md#keeping-the-brain-fresh)).

## Related

- [Is Instituta right for me?](use-cases.md)
- [Specification](SPEC.md) (tenancy cases)
- [Configuration](configuration.md)
- [API / MCP usage](api-usage.md)
