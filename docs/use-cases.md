# Is Instituta right for me?

> **Working name.** "Instituta" is a working name and may still change until legal clearance. Do not publish Packagist, GHCR, npm or a public domain until the maintainer says so.

Short guide for people (and their agents) deciding whether Instituta fits. Product scope matches [`SPEC.md`](SPEC.md) cases 1–8 and 10; case 9 is schema only. How to structure a brain after you install: [`organising-your-brain.md`](organising-your-brain.md).

## What it does

Instituta is a self-hosted **company brain**. It holds brand, coding rules, design systems (including shadcn registries), ideas and plans so humans and AI agents read the **same** content under **one** contract (UI, MCP, REST, Artisan).

- **Git is the durable store.** You point Instituta at a git, GitHub or local folder source. The search index and graph are derived from those files. MVP sync is **read-only**.
- **Writes are proposals.** Agents and people with a key that holds `brain:write` and an owner or member role propose changes; people accept or reject them. For Git sources, accepted proposals become a branch and a pull request on the source; for local sources they become a review workspace on the server. Never a direct write to the durable store.
- **Everything is scoped.** Organisation → companies (your own company or a client) → products. A session or API key is bound to one scope. Resolution prefers **product over company over organisation**, and each value keeps its origin. A product can turn inheritance off.
- **Organisation-level sources reach inheriting products** through normal inheritance. A **shared** flag on a source is saved today but does not change who can read it yet (see [organising-your-brain](organising-your-brain.md#shared-sources)).

## Who it is for

| You are… | Typical shape | SPEC cases |
| -------- | ------------- | ---------- |
| A freelancer with clients | One organisation; your own company for personal material; one client company per client; products under each client when useful | 1, 4, 5, 8 |
| A company with its own products | One organisation with products under your own company. Use inheritance for company-wide and organisation-wide rules. | 1, 2 |
| An agency with many clients and products | One organisation; own company for agency material (sources at organisation or own-company scope); many client companies × products; export and offboarding when a client leaves | 2, 4, 8 |
| Mixed: freelance clients plus your own product line | Same organisation; client companies for client work and for your own product line until own-company products ship; turn inheritance off on products that must stay separate | 2, 3, 4 |

Also useful when several people or agents work in the same perimeter with roles and grants (case 10), or when one product mixes public and internal items by classification (case 7).

## What it is not

Do not pick Instituta if you mainly need:

- A **project tracker** (tickets, assignees, progress bars, Gantt charts). Knowledge items can carry dates; that is not project management.
- A **proxy or key store** for other products. Instituta never proxies writes to other qiick apps and never holds their keys.
- **Unscoped chat** or a general assistant over every tenant at once. Keys and sessions stay inside one scope.
- **A file store**, OCR of scanned documents, or a marketplace of connectors. Uploaded Markdown and text files keep only their text as native documents, and a connected AI saves the text of PDF and Office files ([ADR 0030](adr/0030-document-uploads-in-the-native-store.md)); images, PDFs and Office files in registered sources enter as assets (text extracted locally where supported).
- **qiick Cloud multi-tenant hosting** as a product feature today. The schema must not block it later; each paying customer is planned as an isolated installation (case 9), not one shared brain.

## Setup in brief

1. Install and create the first organisation and owner ([installation](installation.md)).
2. Shape companies and products, then add sources under the right scope ([organising-your-brain](organising-your-brain.md)).
3. Issue scoped API keys under **Settings → API keys**; use MCP or REST with the same perimeter ([api-usage](api-usage.md)).
4. Keep the scheduler and a queue worker running so sources stay in sync ([installation](installation.md#keeping-the-brain-fresh)).

## Related

- [Working with Instituta through your AI agent](working-with-your-agent.md)
- [Organising your brain](organising-your-brain.md)
- [Specification](SPEC.md)
- [Installation](installation.md)
- [Configuration](configuration.md)
