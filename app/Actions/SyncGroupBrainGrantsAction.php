<?php

declare(strict_types=1);

namespace App\Actions;

use App\Brain\Enums\RoleEnum;
use App\Brain\Enums\ScopeTypeEnum;
use App\Brain\Enums\VisibilityEnum;
use App\Data\BrainGrantData;
use App\Models\UserGroup;
use App\Services\Authorization\BrainGrantGovernanceService;
use App\Services\Authorization\BrainGrantService;
use App\Services\Authorization\PerimeterShareCacheService;
use Illuminate\Auth\Access\AuthorizationException;
use Qiick\Access\Enums\GrantSubjectEnum;
use Qiick\Access\Principals\PrincipalDirectory;
use Qiick\Access\Resources\WriteResourceGrantAction;

/** Provisions one group predicate and lets the package follow live memberships at read time. */
final readonly class SyncGroupBrainGrantsAction
{
    public function __construct(
        private WriteBrainGrantAction $write,
        private WriteResourceGrantAction $resourceGrants,
        private BrainGrantService $grants,
        private BrainGrantGovernanceService $governance,
        private PrincipalDirectory $principals,
        private PerimeterShareCacheService $shareCache,
    ) {}

    /** @param list<array{organisation_id: string, scope_type: string, scope_id: string, role: string, max_visibility: ?string, areas: list<string>, path_prefixes: list<string>}>|null $accesses */
    public function execute(UserGroup $group, ?array $accesses): void
    {
        $organisationId = $group->organisation_id;

        if ($organisationId === null) {
            if ($accesses !== null && $accesses !== []) {
                throw new AuthorizationException;
            }

            return;
        }

        $this->governance->changeGroupAccess($group, $accesses !== null && $accesses !== [], function (bool $isProvisioning) use ($group, $accesses, $organisationId): void {
            $hasAccess = $this->grants->forGroup($group);

            if ($accesses !== null) {
                foreach ($hasAccess as $existing) {
                    if ($existing->publicId !== null) {
                        $this->resourceGrants->revoke($existing->publicId, $organisationId, 'group-access-updated');
                    }
                }

                foreach ($accesses as $access) {
                    if ($access['organisation_id'] !== $organisationId) {
                        throw new AuthorizationException;
                    }

                    $role = RoleEnum::from($access['role']);
                    $this->write->execute(GrantSubjectEnum::Group, $group->id, $organisationId, new BrainGrantData(
                        $access['scope_id'], ScopeTypeEnum::from($access['scope_type']), $role,
                        $access['max_visibility'] === null ? GrantOrganisationAccessAction::defaultVisibilityFor($role) : VisibilityEnum::from($access['max_visibility']),
                        $access['areas'], $access['path_prefixes'],
                    ), isProvisioning: $isProvisioning);
                }
            }

            if ($accesses !== [] && ($accesses !== null || $hasAccess->isNotEmpty())) {
                foreach ($group->users()->get() as $user) {
                    $this->principals->forMember($user, $organisationId, isProvisioning: true);
                }
            }

            $this->shareCache->forgetVisibleScopesForGroup($group);

            foreach ($hasAccess as $existing) {
                $this->shareCache->bumpReviewGeneration($existing->scopeType, $existing->scopeId);
            }

            if ($accesses !== null) {
                foreach ($accesses as $access) {
                    $this->shareCache->bumpReviewGeneration(
                        ScopeTypeEnum::from($access['scope_type']),
                        $access['scope_id'],
                    );
                }
            }
        });
    }
}
