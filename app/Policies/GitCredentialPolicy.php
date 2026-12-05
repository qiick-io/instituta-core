<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\GitCredential;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;

/**
 * Only holders of can-manage-git-credentials may manage organisation Git credentials (#492).
 */
class GitCredentialPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolverService $permissions,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->permissions->hasPermission($user, PermissionEnum::CanManageGitCredentials->value);
    }

    public function view(User $user, GitCredential $gitCredential): bool
    {
        return $this->viewAny($user) && $this->sameOrganisation($user, $gitCredential);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, GitCredential $gitCredential): bool
    {
        return $this->view($user, $gitCredential);
    }

    public function delete(User $user, GitCredential $gitCredential): bool
    {
        return $this->view($user, $gitCredential);
    }

    private function sameOrganisation(User $user, GitCredential $gitCredential): bool
    {
        return $user->principals()
            ->where('organisation_id', $gitCredential->organisation_id)
            ->whereNull('deactivated_at')
            ->exists();
    }
}
