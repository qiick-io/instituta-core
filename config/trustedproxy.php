<?php

declare(strict_types=1);

$configuredProxies = env('TRUSTED_PROXIES');

return [
    // Managed ingress keeps Laravel's platform defaults when no list is configured.
    'proxies' => is_string($configuredProxies) && trim($configuredProxies) !== ''
        ? array_values(array_filter(
            array_map(trim(...), explode(',', $configuredProxies)),
            static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false,
        ))
        : null,
];
