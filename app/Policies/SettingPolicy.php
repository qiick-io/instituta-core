<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;

/**
 * Shared branding and defaults require instance authority because they affect every organisation.
 */
class SettingPolicy
{
    public function __construct(private EffectivePermissionResolverService $permissions) {}

    public function update(User $user): bool
    {
        return $this->permissions->isSuperAdmin($user);
    }
}
