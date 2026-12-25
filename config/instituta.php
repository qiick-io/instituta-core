<?php

declare(strict_types=1);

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
        'enabled' => true,
        'rate_limit_per_minute' => (int) env('INSTITUTA_MCP_RATE_LIMIT', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ingest
    |--------------------------------------------------------------------------
    |
    | The never-ingest denylist is an instance setting (Settings →
    | Authentication & security), not an env value. The brain module reader
    | receives it as ReadRequestData input and never reads settings itself.
    |
    */

    'ingest' => [
        'local_source_roots' => array_filter([env('INSTITUTA_LOCAL_SOURCE_ROOT')], 'is_string'),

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

    /*
    |--------------------------------------------------------------------------
    | Activity log retention defaults
    |--------------------------------------------------------------------------
    |
    | Used until a super-admin saves Settings → General. The entry limits are sized
    | for a 1 GB MySQL: 25,000 entries take about 90 MB, indexes and hash chain included.
    |
    */

    'activity_retention' => [
        'max_age_days' => (int) env('ACTIVITYLOG_CLEAN_AFTER_DAYS', 365),
        'keep_latest' => 2_000,
        'max_rows' => 25_000,
        // Free database space you vouch for. A database server does not report it to its clients.
        'seal_max_megabytes' => (int) env('INSTITUTA_ACTIVITY_SEAL_MAX_MB', 100),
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

    /*
    |--------------------------------------------------------------------------
    | Phone notifications (Web Push)
    |--------------------------------------------------------------------------
    |
    | The VAPID key pair identifies this instance to the push services (RFC 8292).
    | Without it no phone can register. Replacing it means that every phone must
    | register again. The subject is an https or mailto address, APP_URL by default.
    |
    */

    'web_push' => [
        'public_key' => env('INSTITUTA_VAPID_PUBLIC_KEY'),
        'private_key' => env('INSTITUTA_VAPID_PRIVATE_KEY'),
        'subject' => env('INSTITUTA_VAPID_SUBJECT'),
    ],

];
