<?php

declare(strict_types=1);

return [
    'mcp_enabled' => 'instituta.mcp.enabled',
    'subject_provider' => 'users',
    'grant_binding_column' => 'api_key_id',
    'access_token_ttl_minutes' => env('MCP_OAUTH_ACCESS_TOKEN_TTL_MINUTES', '15'),
    'cimd' => ['enabled' => env('MCP_OAUTH_CIMD_ENABLED', true)],
];
