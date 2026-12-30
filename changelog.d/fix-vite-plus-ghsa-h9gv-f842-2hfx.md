### Security

- **Vite+ 1.12.0** (GHSA-h9gv-f842-2hfx, CVE-2026-162169). The `vite-plus` development toolchain and the matching `vite` alias to `@voidzero-dev/vite-plus-core` move from 1.8.0 / 8.3.8001 to 1.12.0 / 8.4.5000, so shell completion no longer runs a repository-controlled local `vite-plus` package. This is development tooling only and is not shipped in the built assets.
