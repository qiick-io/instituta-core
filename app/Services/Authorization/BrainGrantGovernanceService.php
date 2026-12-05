<?php

declare(strict_types=1);

namespace App\Services\Authorization;

use App\Brain\Enums\VisibilityEnum;
use App\Models\Organisation;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup as ProductUserGroup;
use App\Services\BrainClientsService;
use Closure;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Qiick\Access\Contracts\ActorResolverContract;
use Qiick\Access\Contracts\ResourceGrantGovernanceContract;
use Qiick\Access\Contracts\ResourceRoleDelegationContract;
use Qiick\Access\Contracts\TeamContextContract;
use Qiick\Access\Data\ResourceGrantData;
use Qiick\Access\Groups\UserGroup;
use Qiick\Access\SuperAdminMutex;

/** Holds authorized product provisioning and records package lifecycle writes in the activity log. */
final class BrainGrantGovernanceService implements ResourceGrantGovernanceContract, ResourceRoleDelegationContract
{
    private bool $isProvisioning = false;

    public function __construct(
        private readonly ActorResolverContract $actors,
        private readonly TeamContextContract $teams,
        private readonly RoleGrantService $roles,
    ) {}

    /** @template Result
     * @param  Closure(): Result  $write
     * @return Result
     */
    public function provision(Closure $write): mixed
    {
        $wasProvisioning = $this->isProvisioning;
        $this->isProvisioning = true;

        try {
            return $write();
        } finally {
            $this->isProvisioning = $wasProvisioning;
        }
    }

    /** @template Result
     * @param  Closure(bool): Result  $write
     * @return Result
     */
    public function changeGroupAccess(ProductUserGroup $group, bool $isReplacingGrants, Closure $write): mixed
    {
        $connection = $group->getConnection();
        SuperAdminMutex::assertCommittedIsolation($connection);

        return $connection->transaction(function () use ($group, $isReplacingGrants, $write, $connection): mixed {
            SuperAdminMutex::acquire($connection);
            if ($this->isProvisioning && Auth::user() === null) {
                return $write(true);
            }

            $hasGroupGrants = app(BrainGrantService::class)->forGroup($group)->isNotEmpty();

            if (! $isReplacingGrants && ! $hasGroupGrants) {
                return $write(false);
            }

            $actor = Auth::user();
            $organisationId = $group->organisation_id;

            if (! $actor instanceof User || $organisationId === null || $organisationId !== $this->teams->currentId()
                || app(BrainClientsService::class)->ownerOrganisationIdFor($actor) !== $organisationId) {
                throw new AuthorizationException;
            }

            $perimeter = app(BrainClientsService::class)->ownerPerimeter($actor, $organisationId);

            if ($perimeter === null || $perimeter->maxVisibility !== VisibilityEnum::Restricted || $perimeter->isLimited()
                || ! app(BrainPerimeterQueryService::class)->restrict(Organisation::query(), $perimeter, BrainResourceRegistryService::MANAGE)
                    ->whereKey($organisationId)->exists()) {
                throw new AuthorizationException;
            }

            return $this->provision(fn () => $write(true));
        });
    }

    public function authorize(?string $organisationId, string $operation): ?int
    {
        $context = $this->actors->current();
        $actor = Auth::user();

        if ($context->isApiActor()) {
            throw new AuthorizationException;
        }

        if ($this->isProvisioning) {
            return $actor instanceof User ? $actor->id : null;
        }

        if (! $actor instanceof User || ! $actor->is_active || $this->teams->currentId() !== $organisationId
            || str_starts_with($operation, 'provision-') || str_starts_with($operation, 'bypass-')) {
            throw new AuthorizationException;
        }

        return $actor->id;
    }

    public function assertDelegable(ResourceGrantData $grant): void
    {
        // The resource writer verifies containment under its mutex before calling this hook.
    }

    public function record(Connection $database, string $operation, ?array $before, ?array $after): void
    {
        $identity = $after ?? $before ?? [];

        activity('access')
            ->event($operation)
            ->withProperties(array_intersect_key($identity, array_flip(['public_id', 'organisation_id', 'resource_type'])))
            ->log('Resource access changed');
    }

    public function assertRoleChange(Model&Authenticatable $subject, array $roleIds, ?string $organisationId): void
    {
        $this->assertAssignableRoles($roleIds, $organisationId);
    }

    public function assertGroupChange(UserGroup $group, string $operation, ?Authenticatable $member, array $roleIds, ?DateTimeImmutable $startsAt, ?DateTimeImmutable $expiresAt): void
    {
        if (in_array($operation, ['group-membership', 'group-restore'], true)) {
            $roleIds = array_values($group->roles()->pluck('roles.id')->map(intval(...))->all());
        }

        $this->assertAssignableRoles($roleIds, $group->organisation_id);
    }

    public function assertPrincipalActivation(Authenticatable $user, ?string $organisationId, ?string $principalPublicId): void
    {
        if (! $user instanceof User || $organisationId === null) {
            throw new AuthorizationException;
        }
    }

    /** @param list<int> $roleIds */
    private function assertAssignableRoles(array $roleIds, ?string $organisationId): void
    {
        $validRoles = Role::query()->whereKey($roleIds)->where('guard_name', 'web')
            ->where(fn ($roles) => $roles->where('organisation_id', $organisationId)->orWhereNull('organisation_id'))->get();

        if ($validRoles->count() !== count(array_unique($roleIds))) {
            throw new AuthorizationException;
        }

        // Provisioning callers (install, invitation accept) already checked authority outside.
        if ($this->isProvisioning) {
            return;
        }

        $actor = Auth::user();

        if (! $actor instanceof User
            || $validRoles->modelKeys() !== array_values(array_intersect(
                $validRoles->modelKeys(),
                $this->roles->grantableRoles($actor)->modelKeys(),
            ))) {
            throw new AuthorizationException;
        }
    }
}
