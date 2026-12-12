<?php

declare(strict_types=1);

$legacyCimdEnabled = env('MCP_OAUTH_CIMD_ENABLED');

return [
    'mcp_enabled' => 'instituta.mcp.enabled',
    'subject_provider' => 'users',
    'grant_binding_column' => 'api_key_id',
    'access_token_ttl_minutes' => env('MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES', '15'),
    'cimd' => [
        'consent_displays_metadata_document_host' => true,
        // The package warns about this retired key while the upgrade carries an opt-out over.
        ...($legacyCimdEnabled === null ? [] : ['enabled' => $legacyCimdEnabled]),
    ],
];
