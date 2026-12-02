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
];
