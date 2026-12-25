# Security Policy

## Supported versions

| Version                            | Supported                                                            | Supported until                 |
| ---------------------------------- | -------------------------------------------------------------------- | ------------------------------- |
| 1.x (latest minor)                 | Yes: security fixes ship as a patch release of the latest 1.x minor  | 2028-03-17                      |
| 1.x (older minors)                 | No: upgrade to the latest 1.x minor (no breaking changes within 1.x) | Ended when the next minor ships |
| 1.0.0 betas and release candidates | Until 1.0.0 is released, the latest pre-release only                 | 1.0.0                           |
| 0.x and earlier                    | No                                                                   | Ended                           |

1.x runs on Laravel 13, whose security fixes end on 2028-03-17. After that day Instituta could not fix a flaw in the framework under it, so 1.x ends on the same day instead of after the usual five years. The date is never moved to an earlier day (Cyber Resilience Act, Art. 13(8)). A later major version on a newer Laravel gets its own date.

Run the latest release of the 1.x line: the Docker image tag and `composer.json` carry the version, and the sidebar shows it.

How scopes, keys and grants keep tenants apart is in [`docs/SPEC.md`](docs/SPEC.md) (§3, §5) and [`docs/CONTRACTS.md`](docs/CONTRACTS.md).

## Server permission perimeter

Indexed brain data requires a verified session or credential, including when a command reads or exports data from the server database. The database-free `instituta:read --path` and stdio `instituta:mcp --path` commands read files the caller already has permission to open on disk. They are outside the server permission perimeter and are excluded from the indexed-surface conformance suite.

Set `INSTITUTA_API_KEY` for indexed client export and API-key listing. The credential must cover the requested company for export or belong to the requested principal for key listing. The CLI cannot verify an IP allowlist. Personal-data export for another person requires an owner-equivalent key issued to an active instance super-admin.

## Reporting a vulnerability

Please do not open a public issue. Use GitHub's private vulnerability reporting ("Report a vulnerability" on the Security tab of `qiick-io/instituta-core`). We aim to acknowledge reports within 72 hours.

Fixes ship as a patch release of the latest minor, with a security advisory on GitHub and a post on the Qiick blog (https://qiick.io/en/blog/tag/security).

## What leaves the server

Instituta has no telemetry. The brain stays on your server. The following features send data to services you configure.

- **Git sources** (`git`, `github`) are fetched over HTTPS. Accepted proposals are pushed to review branches with the source's linked organisation credential when it has write access. GitHub sources also open a pull request with that credential.
- **Embeddings** (`AI_EMBEDDINGS_ENABLED=false` by default): section text is sent to the embeddings endpoint in `config/ai.php` (a local OpenAI-compatible server by default).
- **The in-app assistant** (off by default; an administrator turns it on in Settings → AI → Models, and the change is audited): the questions users type and the brain sections its tools read are sent to the provider in `config/ai.php`.

Agents reach the brain only through the MCP and REST contract, with a key bound to one scope and permissions that never exceed their issuer; every call is logged without content. Agent writes always land as proposals a person reviews (`brain:write` on the key; never direct durable-store writes).

Ingest fails closed: files that look like secrets or personal data (private keys, API tokens, `.env` bodies, passwords in URLs, email addresses, phone numbers) are skipped, and the sync report records only the file and the reason, never the match. Reports showing data leaving the server in any other way are treated as critical.
