<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\RoleEnum as BrainRoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Models\Organisation;
use App\Models\Principal;
use App\Models\User;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\SessionPerimeterService;
use Illuminate\Support\Facades\DB;
use Qiick\Access\Contracts\PrincipalDirectoryContract;
use Qiick\Access\Enums\GrantSubjectEnum;

/**
 * Gives a dashboard user a perimeter in an organisation: their person principal plus an
 * organisation-wide grant.
 *
 * Every brain screen resolves its perimeter from the signed-in user's person principal
 * ({@see SessionPerimeterService}). A user without one signs in to an empty
 * app, so every way of creating a user (install, `instituta:create-user`, the Users admin
 * page) goes through this action. Calling it again for the same user and organisation
 * updates the grant instead of adding a second principal.
 */
class GrantOrganisationAccessAction
{
    public function __construct(
        private readonly PrincipalDirectoryContract $principals,
        private readonly BrainGrantGovernanceService $governance,
        private readonly BrainGrantService $grants,
        private readonly WriteBrainGrantAction $writeGrant,
    ) {}

    /**
     * @param  VisibilityEnum|null  $maxVisibility  Widest visibility the grant reads; defaults
     *                                              from the role (owner restricted, member internal, guest public).
     */
    public function execute(User $user, Organisation $organisation, BrainRoleEnum $role, ?VisibilityEnum $maxVisibility = null): Principal
    {
        return $this->governance->provision(fn (): Principal => DB::transaction(function () use ($user, $organisation, $role, $maxVisibility): Principal {
            $stored = $this->principals->forMember($user, $organisation->id, isProvisioning: true);
            $principal = Principal::query()->findOrFail($stored->id);
            $current = $this->grants->directScopeGrant($principal, ScopeTypeEnum::Organisation, $organisation->id);
            $visibility = $maxVisibility ?? self::defaultVisibilityFor($role);

            if ($current?->role !== $role || $current->visibility !== $visibility || $current->areas !== [] || $current->pathPrefixes !== []) {
                $this->writeGrant->execute(
                    GrantSubjectEnum::Principal, $principal->id, $organisation->id,
                    new BrainGrantData($organisation->id, ScopeTypeEnum::Organisation, $role, $visibility, publicId: $current?->publicId),
                    isProvisioning: true,
                );
            }

            return $principal;
        }));
    }

    /**
     * Owners see everything, members the internal content, guests only what is public.
     */
    public static function defaultVisibilityFor(BrainRoleEnum $role): VisibilityEnum
    {
        return match ($role) {
            BrainRoleEnum::Owner => VisibilityEnum::Restricted,
            BrainRoleEnum::Member => VisibilityEnum::Internal,
            BrainRoleEnum::Guest => VisibilityEnum::Public,
        };
    }
}
