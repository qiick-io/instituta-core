<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;

/**
 * Permissions come from PermissionEnum, so they are only listed and re-synced, with
 * `can-show-permissions` / `can-edit-permissions`.
 *
 * Copied from excubia-app.
 */
class PermissionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(PermissionEnum::CanShowPermissions->value);
    }

    /**
     * The sync reseeds the global built-in roles every organisation uses, so only the instance
     * super-admin runs it (#434).
     */
    public function sync(User $user): bool
    {
        return $user->can(PermissionEnum::CanEditPermissions->value)
            && app(EffectivePermissionResolverService::class)->isSuperAdmin($user);
    }
}
