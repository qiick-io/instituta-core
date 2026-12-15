# Troubleshooting

## MCP returns HTTP 403 with Cloudflare error 1010

On Laravel Cloud or a Cloudflare-fronted host, a non-browser client may receive HTTP 403 with `error code: 1010` from Cloudflare Browser Integrity Check. The edge blocks the request before Instituta checks its token. Record the timestamp and `CF-Ray` response header for the operator. [Cloudflare error 1010](https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-1xxx-errors/error-1010/)

Turn off **Browser Integrity Check** for the Instituta environment. This was applied to production on 2026-12-15. If you manage the Cloudflare zone, set Browser Integrity Check to **Off** for the Instituta hostname and exact path `/mcp`. If Laravel Cloud manages the setting, contact its support with the recorded ray ID and timestamp. [Deployment runbook](runbooks/deploy.md#known-issue-mcp-clients-can-receive-cloudflare-error-1010)

Repeat the MCP request from a non-browser client. A successful authenticated request reaches the MCP server. An unauthenticated request returns 401 with `WWW-Authenticate` from Instituta.
