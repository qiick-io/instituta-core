<?php

declare(strict_types=1);

use App\Services\DenylistGuardService;

return [

    /*
    |--------------------------------------------------------------------------
    | MCP (HTTP)
    |--------------------------------------------------------------------------
    |
    | HTTP MCP is available by default. Writes are proposals gated by brain:write.
    |
    */

    'mcp' => [
        'api_key_max_lifetime_days' => (int) env('INSTITUTA_MCP_API_KEY_MAX_LIFETIME_DAYS', 365),
        'enabled' => (bool) env('INSTITUTA_MCP_ENABLED', true),
        'rate_limit_per_minute' => (int) env('INSTITUTA_MCP_RATE_LIMIT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotency-Key records (#379)
    |--------------------------------------------------------------------------
    |
    | Where qiick/laravel-http-basics keeps Idempotency-Key records. `database`
    | (the default here) uses the bounded `idempotency_records` table, pruned
    | hourly by the scheduler. `cache` relies on the cache store's own expiry.
    |
    */

    'idempotency_store' => env('HTTP_BASICS_IDEMPOTENCY_STORE', 'database'),

    /*
    |--------------------------------------------------------------------------
    | Proposal decisions (#197)
    |--------------------------------------------------------------------------
    |
    | Accepting a write proposal is a human decision. Off by default: agent and
    | service keys may reject over REST. REST keys can never accept a proposal
    | they or their principals opened. Decisions are unavailable over MCP.
    |
    */

    'proposals' => [
        'agents_can_accept' => (bool) env('INSTITUTA_AGENTS_CAN_ACCEPT_PROPOSALS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ingest
    |--------------------------------------------------------------------------
    |
    | Never-ingest tokens from INSTITUTA_INGEST_DENYLIST (comma-separated,
    | trimmed, lowercased; empty entries dropped). Default is empty: installs
    | that must refuse named organisations set the env. The brain module reader
    | receives these as ReadRequestData input and never calls config() itself;
    | the app layer copies this list when wiring ingest / CLI / MCP.
    |
    */

    'ingest' => [
        'local_source_roots' => array_filter([env('INSTITUTA_LOCAL_SOURCE_ROOT')], 'is_string'),

        'denylist' => DenylistGuardService::parseTokens(
            (string) env('INSTITUTA_INGEST_DENYLIST', ''),
        ),

        'git_allowed_hosts' => env('INSTITUTA_GIT_ALLOWED_HOSTS', 'github.com:443'),
        'git_timeout_seconds' => (int) env('INSTITUTA_GIT_TIMEOUT_SECONDS', 120),
        'git_max_mib' => (int) env('INSTITUTA_GIT_MAX_MIB', 128),
    ],

    'files_disk' => env('INSTITUTA_FILES_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Source webhooks
    |--------------------------------------------------------------------------
    |
    | Inbound push webhooks are authenticated by signature and replay-protected
    | by delivery id. The replay TTL covers the window in which a delivery id is
    | refused as a duplicate.
    |
    */

    'webhooks' => [
        'replay_ttl_seconds' => (int) env('INSTITUTA_WEBHOOK_REPLAY_TTL_SECONDS', 86400),
    ],

    'snapshot_retention' => [
        'session_days' => 30,
        'snapshot_days' => 90,
        'schedule' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Organisation invitations
    |--------------------------------------------------------------------------
    |
    | Single-use hashed tokens emailed to invitees. Public registration stays
    | off; new accounts arrive through this flow, admin creation, or CLI.
    |
    */

    'invitations' => [
        'ttl_days' => max(1, (int) env('INSTITUTA_INVITATION_TTL_DAYS', 7)),
    ],

];
