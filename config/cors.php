<?php

declare(strict_types=1);

return [
    'paths' => ['api/*', '.well-known/*', 'oauth/register', 'oauth/token', 'oauth/revoke', 'mcp'],
    'allowed_methods' => ['*'],
    'allowed_origins' => ['*'],
    'allowed_origins_patterns' => [],
    'allowed_headers' => ['*'],
    'exposed_headers' => ['WWW-Authenticate', 'MCP-Protocol-Version', 'Retry-After', 'RateLimit', 'RateLimit-Policy'],
    'max_age' => 0,
    'supports_credentials' => false,
];
