<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;

return [
    'permission_enum' => PermissionEnum::class,

    // Instituta creates its organisation-bound tables before the dependent brain tables.
    'migrations' => [
        'groups' => false,
        'principals' => false,
        'locks' => true,
    ],

    'resource_grants' => [
        'enabled' => true,
        'migrations' => true,
        'prune_days' => 365,
        'schedule' => true,
    ],

    // Shared identity confirmation for protected pages and sensitive actions (docs/identity-confirmation.md).
    'step_up' => [
        'enabled' => true,
        'guard' => 'web',
    ],

    'passwords' => [
        // Product words a password may not be built from (NIST SP 800-63B-4 context-specific words).
        'context_words' => ['instituta', 'qiick'],
    ],
];
