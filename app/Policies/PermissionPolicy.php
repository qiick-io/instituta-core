<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;

/**
 * The catalogue is readable with `can-show-permissions`. Synchronising it changes
 * the shared definitions and requires instance authority.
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
        return app(EffectivePermissionResolverService::class)->isSuperAdmin($user);
    }
}
