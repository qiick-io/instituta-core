# Troubleshooting

## MCP search returns an HTML firewall block

An HTML HTTP 403 with a `CF-Ray` header can come from the firewall before Instituta receives the request. Record the timestamp and Ray ID so the operator can identify the block. When the rule supports a custom block response, configure HTTP 403 with `application/json` and a short message such as `{"error":"Request blocked by the firewall"}`. Keep the existing block action. For a managed firewall, ask the provider whether it can return a JSON block response for the matched rule. [Cloudflare custom block responses](https://developers.cloudflare.com/waf/custom-rules/create-dashboard/#configure-a-custom-response-for-blocked-requests)

## MCP returns HTTP 403 with Cloudflare error 1010

On Laravel Cloud or a Cloudflare-fronted host, a non-browser client may receive HTTP 403 with `error code: 1010` from Cloudflare Browser Integrity Check. The edge blocks the request before Instituta checks its token. Record the timestamp and `CF-Ray` response header for the operator. [Cloudflare error 1010](https://developers.cloudflare.com/support/troubleshooting/http-status-codes/cloudflare-1xxx-errors/error-1010/)

Turn off **Browser Integrity Check** for the Instituta environment. If you manage the Cloudflare zone, set Browser Integrity Check to **Off** for the Instituta hostname and exact path `/mcp`. If Laravel Cloud manages the setting, contact its support with the recorded ray ID and timestamp. [Deployment runbook](runbooks/deploy.md#known-issue-mcp-clients-can-receive-cloudflare-error-1010)

Repeat the MCP request from a non-browser client. A successful authenticated request reaches the MCP server. An unauthenticated request returns 401 with `WWW-Authenticate` from Instituta.

## MCP client rejects a review decision set state

If the client reports an invalid `decision_set.state` for `instituta_reviews`, refresh its tool discovery or reconnect it. Compare the `decision_set.state` enum in the server's `tools/list` response with the [review contract](CONTRACTS.md#3135-instituta_reviews-and-instituta_review_prepare). A current schema includes `queued` and `processing` for sets the person has already confirmed.
