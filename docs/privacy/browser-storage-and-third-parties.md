# Browser storage and third parties

What this product stores in the browser (cookies, `localStorage`, `sessionStorage`, IndexedDB) and every third-party origin the browser contacts, for the ePrivacy Directive and GDPR. "Strictly necessary" means the item is needed to serve the page or run a feature the person asked for; "user-requested preference" means it remembers a choice the person made and is not strictly necessary, so it needs consent where the ePrivacy Directive applies.

A PR that adds a cookie, a browser-storage key or an outbound browser request updates this page.

## Cookies

| Name                | Purpose                                                        | Lifetime                          | Category                  |
| ------------------- | -------------------------------------------------------------- | --------------------------------- | ------------------------- |
| `instituta-session` | Session identification (name from `SESSION_COOKIE`, default `<app-slug>-session`) | `SESSION_LIFETIME` (120 minutes) | Strictly necessary      |
| `XSRF-TOKEN`        | CSRF token, read by JavaScript and sent as `X-XSRF-TOKEN`      | Session                           | Strictly necessary      |
| `appearance`        | Theme choice (light/dark/system), applied before paint for SSR hydration | 365 days                          | User-requested preference |
| `sidebar_state`     | Sidebar expanded or collapsed (set by the shadcn `Sidebar`)    | 7 days                            | User-requested preference |

`instituta-session` is `HttpOnly`; `XSRF-TOKEN` must be readable by JavaScript. Both are `Secure` when served over HTTPS and `SameSite=Lax`. `appearance` and `sidebar_state` are not `HttpOnly` and are not `__Host-` prefixed.

## Browser storage

### localStorage

| Key                                        | Purpose                          | Category                  |
| ------------------------------------------ | -------------------------------- | ------------------------- |
| `appearance`                               | Theme choice (light/dark/system) | User-requested preference |
| `instituta.palette.recent.{publicUserId}`  | Command palette recent pages, per user | User-requested preference |
| `qiick.text-size` | Text size selected in Appearance | User-requested preference |
| `qiick.reading-font` | Optional Verdana reading font selected in Appearance | User-requested preference |

### sessionStorage and IndexedDB

None.

### Service worker and push subscription

A person who registers a phone for notifications installs the service worker `/sw.js` and a push subscription in that browser. This runs a feature the person asked for. The service worker shows notifications and opens their page. It caches nothing. **Remove** in the profile deletes both from the current phone. After signing out, or when the server ended the registration, the browser deletes them the next time someone signs in there.

## Third-party origins the browser contacts

None by default. A browser that a person registered for notifications keeps its own connection to the push service of its maker, as for every website. Fonts, realtime and all scripts are served from the operator's own infrastructure (see below); the browser contacts no third-party origin unless the operator configures one.

Server-side destinations (the AI provider when the assistant is on, and the source webhooks and Git remotes the operator sets up) are described in [privacy.md](privacy.md); they are not browser requests.

## Self-hosted, no external dependency

- **Fonts:** `@fontsource-variable/geist` and `@fontsource-variable/geist-mono` are bundled in the build and served from the same origin. The alternate reading style uses Verdana or a locally available fallback.
- **Realtime:** Laravel Reverb is self-hosted; the `pusher-js` client is bundled, so the WebSocket connects to the operator's own server.
- **Vite dev server:** present only in local development, never in a production build.
- **npm dependencies:** bundled by Vite; the browser loads no runtime CDN script, style or font.