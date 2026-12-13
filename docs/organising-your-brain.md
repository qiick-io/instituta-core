# Organising your brain

> **Working name.** "Instituta" is a working name pending legal clearance. This repository stays private; do not publish Packagist, GHCR, npm or a public domain until the maintainer says so.

How to place organisations, companies, products and sources so inheritance and perimeters stay clear. Grounded in [`SPEC.md`](SPEC.md) cases 1–8 and 10 (case 9 schema only) and the shipped tenancy model (`organisation` → `company` kind `own`|`client` → `product` with `inherits_from_parent`). For whether Instituta fits at all, start with [`use-cases.md`](use-cases.md).

## The hierarchy

```text
Organisation
├── Own company          (kind: own — created with the organisation)
│   └── (products under the own company: coming soon)
└── Client companies…    (kind: client)
    └── Products…        (create these from the Clients area)
```

| Level | What it is for |
| ----- | -------------- |
| **Organisation** | The tenancy boundary. Members, Git credentials and the Clients list belong to the organisation. Keys and grants are bound to a scope inside it (organisation, company or product). The never-ingest denylist is set for the whole instance. Organisation-level sources hold material every inheriting product may see. |
| **Company** | Either **your company** (`own`) or a **client** (`client`). Clients get their own pages, export and offboarding. |
| **Product** | A product line under a **client** company in the current version. Agents usually resolve “what applies here” at this level. **Coming soon:** products under the own company. |

First-run setup creates the organisation and its own company together. Add client companies and products from the Clients area when you need them. The Clients area lists client companies only; it does not add products under the own company yet.

## Inheritance

When a product **inherits from parent** (`inherits_from_parent = true`, the default), resolved knowledge prefers:

**product → company → organisation**

Each resolved entry keeps its origin. A product-level rule with the same key wins over a company or organisation rule. A product only inherits from **its own** company and the organisation; it never inherits from another client company.

Turn inheritance **off** on a product that must not see parent brand or rules (unrelated products under one company, or a client product that must stay sealed). Grouping of products is always explicit; switching inheritance off never invents group membership.

## Shared sources

Today the **Share across clients and products** flag (`is_shared`) is saved when you add or edit a source, but it does **not** change who can read that source. Organisation-level sources already reach inheriting products through normal inheritance.

**Coming soon:** a company-level source marked shared becomes readable in the other companies and products of the same organisation. Visibility, folder and credential limits still apply. Sharing does not extend writes, export or ownership.

## Examples

### Freelancer with clients

- One organisation (you).
- Own company for your personal brand, rates deck, tooling prefs (sources at organisation or own-company scope).
- One **client** company per client; optional products under a client when they have more than one line of work.
- Put client deliverable repos under that client (and product). Keep your own notes under the own company or organisation scope.

### Company with its own products

- One organisation.
- In the current version, create a **client** company for the product line (or one client company per product group) and put products under it (case 1 or 2). **Coming soon:** products directly under the own company.
- Put shared brand and engineering standards at organisation level (or own-company level as sources).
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
- For your own product line in the current version, use another client company (or companies) with products under it. **Coming soon:** products under the own company.
- Products that must not inherit organisation or company material: set **Inherit from parent** off (case 3).

## When to use a separate installation

Stay in **one** organisation whenever people and agents should share members, credentials and a single Clients list.

Use a **separate installation** (a second first-run setup on another deploy) when:

| Situation | Why |
| --------- | --- |
| **Hosted customers** | Each paying customer is planned as an isolated installation (SPEC case 9). Schema must not block that; do not put two customers’ brains in one organisation. |
| **Working inside someone else’s workspace** | You accept an invitation into *their* installation. Your own brain stays in yours. Sessions and keys never span organisations (case 5). |
| **Legally separate entities** | Different legal owners, retention or offboarding rules. Separate installations keep export and erasure boundaries honest. |

Do not stand up a second installation just to separate two products: use client companies and products (and inheritance off when needed) inside one organisation.

## Placing a source

A source is pinned to a scope: organisation, company or product (`scope_type` plus optional `company_id` / `product_id`).

**Today:** switch to the destination scope in the header scope switcher, then **Add source**. The new source lands in that session perimeter. Prefer:

| Put the source at… | When it holds… |
| ------------------ | -------------- |
| Organisation | Standards and material every inheriting product should see |
| Own company | Your company’s internal brain that is not client-specific |
| Client company | Material for that client as a whole |
| Product | Material for one product only (products exist under client companies today) |

**Coming soon:**

- A **scope selector on the Add source Review step**, so you can choose organisation / company / product (and create a client or product inline when you have permission) without relying only on the header switcher.
- **Move source** between clients or products in the same organisation (permission-gated, password step-up). Until then, place the source correctly at add time; there is no supported UI move in the current version.

After you add a source, keep the scheduler and queue worker running so sync stays current ([installation](installation.md#keeping-the-brain-fresh)).

## Related

- [Is Instituta right for me?](use-cases.md)
- [Specification](SPEC.md) (tenancy cases)
- [Configuration](configuration.md)
- [API / MCP usage](api-usage.md)
