<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\PermissionEnum;
use App\Models\GitCredential;
use App\Models\User;
use App\Services\Authorization\EffectivePermissionResolverService;
use App\Services\PerimeterScopeColumnsService;
use App\Services\SessionPerimeterService;

/**
 * Only holders of can-manage-git-credentials may manage organisation Git credentials (#492).
 *
 * Update and revoke require the session perimeter organisation to match the credential's
 * organisation, so an admin of A who is only a member of B cannot hijack B's credentials.
 */
class GitCredentialPolicy
{
    public function __construct(
        private readonly EffectivePermissionResolverService $permissions,
        private readonly SessionPerimeterService $sessions,
        private readonly PerimeterScopeColumnsService $scopeColumns,
    ) {}

    public function viewAny(User $user): bool
    {
        return $this->permissions->hasPermission($user, PermissionEnum::CanManageGitCredentials->value);
    }

    public function view(User $user, GitCredential $gitCredential): bool
    {
        return $this->viewAny($user) && $this->belongsToSessionOrganisation($gitCredential);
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

    /**
     * Credential organisation must be the current session perimeter organisation.
     * Permission is already resolved in that organisation's Spatie team.
     */
    private function belongsToSessionOrganisation(GitCredential $gitCredential): bool
    {
        $perimeter = $this->sessions->optionalPerimeter(request());

        if ($perimeter === null) {
            return false;
        }

        [$organisationId] = $this->scopeColumns->columnsFor($perimeter);

        return is_string($organisationId) && $organisationId === $gitCredential->organisation_id;
    }
}
