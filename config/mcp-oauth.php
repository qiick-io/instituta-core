<?php

declare(strict_types=1);

return [
    'mcp_enabled' => 'instituta.mcp.enabled',
    'bind_consent_to_browser' => true,
    'subject_provider' => 'users',
    'grant_binding_column' => 'api_key_id',
    'access_token_ttl_minutes' => env('MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES', '15'),
    'cimd' => [
        'consent_displays_metadata_document_host' => true,
    ],
];
