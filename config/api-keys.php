<?php

declare(strict_types=1);

return [
    // The package's deployment check uses the prefix reserved for this product.
    'product_prefix' => env('API_KEYS_PRODUCT_PREFIX', 'ins'),

    // Pre-auth per-IP limit for missing/unknown/invalid tokens on REST and MCP (0 disables).
    'failed_attempts_per_minute' => env('API_KEYS_FAILED_ATTEMPTS_PER_MINUTE', 20),
];
